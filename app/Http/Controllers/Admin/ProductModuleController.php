<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Module;
use App\Models\Product;
use App\Models\ProductModule;
use App\Services\Integrations\IntegrationRegistry;
use App\Services\Modules\ModuleManager;
use App\Services\Provisioning\ComputeTemplateCatalog;
use App\Services\Provisioning\ModuleRequiredOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin per-product module management (show page "Modules" tab).
 *
 * The `product_module` pivot holds one row per product-module pair with an
 * `enabled` flag and the per-product `config` JSON (values encrypted where
 * the schema marks them so). Links are now keyed by module_slug (VARCHAR)
 * instead of module_id; builtins resolve via IntegrationRegistry, plugins via
 * ModuleManager.
 */
class ProductModuleController extends Controller
{
    public function __construct(
        private readonly IntegrationRegistry $registry,
        private readonly ModuleManager $manager,
    ) {}

    /**
     * Resolve a module slug to its display name and whether it is linkable.
     * Builtins are always linkable; plugins must be active.
     *
     * @return array{exists: bool, name: string, isBuiltin: bool, isActivePlugin: bool}
     */
    private function resolveTarget(string $slug): array
    {
        if ($this->registry->has($slug)) {
            return [
                'exists' => true,
                'name' => $this->registry->nameFor($slug),
                'isBuiltin' => true,
                'isActivePlugin' => false,
            ];
        }

        $module = $this->manager->find($slug);

        if ($module === null) {
            return ['exists' => false, 'name' => $slug, 'isBuiltin' => false, 'isActivePlugin' => false];
        }

        $isActive = $module->status === Module::STATUS_ACTIVE;

        return [
            'exists' => true,
            'name' => $module->name,
            'isBuiltin' => false,
            'isActivePlugin' => $isActive,
        ];
    }

    public function toggle(Product $product, string $moduleSlug, Request $request): RedirectResponse
    {
        $target = $this->resolveTarget($moduleSlug);
        abort_unless($target['exists'], 404, 'Module not found.');

        // Builtins are always allowed; plugins must be active
        if (! $target['isBuiltin'] && ! $target['isActivePlugin']) {
            abort(403, 'Only active modules can be enabled on a product.');
        }

        $pivot = ProductModule::query()->firstOrNew([
            'product_id' => $product->id,
            'module_slug' => $moduleSlug,
        ]);

        if ($pivot->exists && $pivot->enabled) {
            $pivot->update(['enabled' => false]);
            $message = "Module {$target['name']} disabled on product {$product->name}.";
        } else {
            $schema = $this->registry->configSchemaFor($moduleSlug);
            $config = $pivot->config ?? [];

            foreach ($schema['fields'] as $field) {
                if (array_key_exists('default', $field) && ! array_key_exists($field['key'], $config)) {
                    $config[$field['key']] = $field['default'];
                }
            }

            $attachedKeys = $product->optionLinks()->with('group')->get()
                ->map(fn ($link) => strtolower(trim((string) ($link->group?->key ?? ''))))
                ->filter()
                ->values()
                ->all();

            $missing = ModuleRequiredOptions::missingKeysFor($moduleSlug, $attachedKeys);

            if ($missing !== []) {
                return back()->withErrors([
                    'module' => "Cannot enable {$target['name']}: the product is missing required Configuration Options (".implode(', ', $missing).'). Attach option groups with those keys on the Options tab first.',
                ]);
            }

            $pivot->fill([
                'enabled' => true,
                'provisioning_mode' => $pivot->provisioning_mode ?? ProductModule::PROVISIONING_MODE_AUTO,
                'config' => $config,
            ])->save();
            $message = "Module {$target['name']} enabled on product {$product->name}.";
        }

        return redirect()
            ->route('admin.products.show', [$product, 'tab' => 'modules'])
            ->with('success', $message);
    }

    /**
     * Per-link Auto/Manual switch. Only the link owner (this product) is
     * affected — other products using the same module keep their own mode.
     */
    public function updateMode(Product $product, string $moduleSlug, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'provisioning_mode' => ['required', 'string', 'in:auto,manual'],
        ]);

        $target = $this->resolveTarget($moduleSlug);
        abort_unless($target['exists'], 404, 'Module not found.');

        $pivot = ProductModule::query()
            ->where('product_id', $product->id)
            ->where('module_slug', $moduleSlug)
            ->first();

        abort_unless($pivot, 404, 'Module is not enabled on this product.');

        $pivot->update(['provisioning_mode' => $validated['provisioning_mode']]);

        return redirect()
            ->route('admin.products.show', [$product, 'tab' => 'modules'])
            ->with('success', "Module {$target['name']} is now {$validated['provisioning_mode']} on product {$product->name}.");
    }

    /**
     * Save the product-level default template for a compute module.
     *
     * Merge-saves: every other config key on the link survives. An empty value
     * clears the default (the server default / first effective template then
     * applies at provision time). A non-empty value is validated against the
     * union of curated templates across active servers — when nothing is
     * curated anywhere the value is accepted as-is and the driver re-validates
     * against the actual server at provision time.
     */
    public function updateTemplateDefault(Product $product, string $moduleSlug, Request $request): RedirectResponse|JsonResponse
    {
        $templateKey = ComputeTemplateCatalog::templateKey($moduleSlug);

        abort_if($templateKey === null, 404, 'This module has no template default.');

        $target = $this->resolveTarget($moduleSlug);
        abort_unless($target['exists'], 404, 'Module not found.');

        $pivot = ProductModule::query()
            ->where('product_id', $product->id)
            ->where('module_slug', $moduleSlug)
            ->first();

        abort_unless($pivot, 404, 'Module is not enabled on this product.');

        $validated = $request->validate([
            'template' => ['nullable', 'string', 'max:64'],
        ]);

        $value = trim((string) ($validated['template'] ?? ''));

        if ($value !== '') {
            $known = array_column(ComputeTemplateCatalog::unionOptions($moduleSlug), 'id');

            if ($known !== [] && ! in_array($value, $known, true)) {
                return back()
                    ->withInput()
                    ->withErrors(['template' => "Unknown or inactive template '{$value}'. Allowed: ".implode(', ', $known)]);
            }
        }

        $existingRaw = is_array($pivot->config) ? $pivot->config : [];
        $decrypted = $this->registry->decryptConfigFor($moduleSlug, $existingRaw);

        if ($value === '') {
            unset($decrypted[$templateKey]);
        } else {
            $decrypted[$templateKey] = $value;
        }

        $encrypted = $this->registry->encryptConfigFor($moduleSlug, $decrypted);
        $pivot->update(['config' => $encrypted]);

        $message = $value === ''
            ? 'Template default cleared — the server default applies.'
            : "Default template set to '{$value}'.";

        // The edit-page card saves over fetch with Accept: application/json.
        // A redirect would be followed by fetch with the same method (only POST
        // is rewritten to GET), landing on the GET-only edit route as a 405 —
        // the save worked, but the UI reported failure. Answer AJAX directly.
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'template' => $value,
                'message' => $message,
            ]);
        }

        return redirect()
            ->route('admin.products.edit', [$product, 'tab' => 'modules'])
            ->with('success', $message)
            ->with('active_tab', 'modules');
    }

    public function updateConfig(Product $product, string $moduleSlug, Request $request): RedirectResponse
    {
        $target = $this->resolveTarget($moduleSlug);
        abort_unless($target['exists'], 404, 'Module not found.');

        $pivot = ProductModule::query()
            ->where('product_id', $product->id)
            ->where('module_slug', $moduleSlug)
            ->first();

        abort_unless($pivot, 404, 'Module is not enabled on this product.');

        $schema = $this->registry->configSchemaFor($moduleSlug);

        // Build validation rules from the config schema
        $rules = [];

        foreach ($schema['fields'] as $field) {
            if (($field['type'] ?? 'text') === 'checkbox') {
                continue;
            }

            $fieldRules = [];

            if (! empty($field['required'])) {
                $fieldRules[] = 'required';
            }

            if (($field['type'] ?? 'text') === 'number') {
                $fieldRules[] = 'numeric';
            }

            $options = $field['options'] ?? null;

            if (($field['type'] ?? 'text') === 'select' && is_array($options) && ! array_is_list($options)) {
                $fieldRules[] = Rule::in(array_keys($options));
            }

            if ($fieldRules !== []) {
                $rules['config.'.$field['key']] = $fieldRules;
            }
        }

        $request->validate($rules);

        // The stored config is the base: keys this form does not render
        // (template restrictions, compute defaults) and blank secrets must
        // survive a save.
        try {
            $stored = $this->registry->decryptConfigFor($moduleSlug, is_array($pivot->config) ? $pivot->config : []);
        } catch (\Throwable) {
            $stored = [];
        }

        $submitted = $request->input('config', []);
        $submitted = is_array($submitted) ? $submitted : [];

        $schemaKeys = [];

        foreach ($schema['fields'] as $field) {
            $key = (string) ($field['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $schemaKeys[] = $key;
            $isSecret = ($field['type'] ?? '') === 'password' || ! empty($field['encrypted']);

            // Unchecked checkboxes send no payload; persist them explicitly.
            if (($field['type'] ?? '') === 'checkbox' && ! array_key_exists($key, $submitted)) {
                $submitted[$key] = false;
            }

            // A blank secret input means "keep the stored value".
            $value = $submitted[$key] ?? null;

            if ($isSecret && ($value === null || (is_string($value) && trim($value) === ''))) {
                unset($submitted[$key]);
            }
        }

        $merged = array_merge($stored, array_intersect_key($submitted, array_flip($schemaKeys)));

        $encrypted = $this->registry->encryptConfigFor($moduleSlug, $merged);

        $pivot->update(['config' => $encrypted]);

        return redirect()
            ->route('admin.products.show', [$product, 'tab' => 'modules'])
            ->with('success', "Configuration saved for module {$target['name']}.");
    }

    /**
     * Restrict a product to a subset of the server's curated templates.
     *
     * Any compute module with selectable templates (Hyper-V by name, Proxmox VE
     * by VMID, Virtualizor by OSID) uses this one endpoint — the per-module
     * identity is absorbed by ComputeTemplateCatalog.
     */
    public function updateAllowedTemplates(Product $product, string $moduleSlug, Request $request): RedirectResponse
    {
        abort_unless(
            ComputeTemplateCatalog::supports($moduleSlug),
            404,
            'This module does not support template restrictions.',
        );

        $target = $this->resolveTarget($moduleSlug);
        abort_unless($target['exists'], 404, 'Module not found.');

        $pivot = ProductModule::query()
            ->where('product_id', $product->id)
            ->where('module_slug', $moduleSlug)
            ->first();

        abort_unless($pivot, 404, 'Module is not enabled on this product.');

        $validated = $request->validate([
            'allowed_templates' => ['nullable', 'array', 'max:50'],
            'allowed_templates.*' => ['string', 'max:64'],
        ]);

        $rawAllowed = $validated['allowed_templates'] ?? $request->input('allowed_templates');

        if ($rawAllowed === null) {
            $rawAllowed = [];
        }

        $sanitized = ComputeTemplateCatalog::sanitizeAllowed($moduleSlug, $rawAllowed);

        if ($sanitized !== []) {
            $known = array_column(ComputeTemplateCatalog::unionOptions($moduleSlug), 'id');

            $knownSet = array_flip($known);
            $unknown = [];
            foreach ($sanitized as $value) {
                if (! isset($knownSet[$value])) {
                    $unknown[] = $value;
                }
            }

            if ($unknown !== []) {
                return back()
                    ->withInput()
                    ->withErrors([
                        'allowed_templates' => 'Unknown templates: '.implode(', ', $unknown)
                            .'. Allowed: '.($known === [] ? '(none curated)' : implode(', ', $known)),
                    ]);
            }
        }

        $existingRaw = is_array($pivot->config) ? $pivot->config : [];
        $decrypted = $this->registry->decryptConfigFor($moduleSlug, $existingRaw);

        if ($sanitized === []) {
            unset($decrypted['allowed_templates']);
        } else {
            $decrypted['allowed_templates'] = $sanitized;
        }

        $encrypted = $this->registry->encryptConfigFor($moduleSlug, $decrypted);
        $pivot->update(['config' => $encrypted]);

        return redirect()
            ->route('admin.products.edit', [$product, 'tab' => 'modules'])
            ->with('success', $target['name'].' template restriction saved.')
            ->with('active_tab', 'modules');
    }
}
