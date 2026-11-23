<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\JsonResponse;
use Tests\TestCase;

/**
 * Sidebar links are pages. An API endpoint in the menu renders as raw JSON
 * when clicked (admin.chat.inbox was one such link), so the menu's route names
 * must all resolve to controller actions that render an HTML response.
 */
class SidebarMenuPageRoutesTest extends TestCase
{
    public function test_no_sidebar_item_points_at_a_json_endpoint(): void
    {
        $jsonRoutes = [];

        foreach ($this->menuRoutes() as $name) {
            $route = Route::getRoutes()->getByName($name);

            if ($route === null) {
                continue;
            }

            $uses = $route->getAction()['uses'] ?? null;

            if (! is_string($uses) || ! str_contains($uses, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $uses, 2);

            if (! class_exists($class) || ! method_exists($class, $method)) {
                continue;
            }

            $type = (new ReflectionMethod($class, $method))->getReturnType();

            if ($type !== null && $this->returnsJson($type)) {
                $jsonRoutes[] = $name;
            }
        }

        $this->assertSame([], array_values(array_unique($jsonRoutes)), 'Sidebar items must be pages, not JSON endpoints.');
    }

    /**
     * @return array<int, string>
     */
    private function menuRoutes(): array
    {
        $routes = [];
        $walk = function (array $items) use (&$walk, &$routes): void {
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $name = $item['route'] ?? null;

                if (is_string($name)) {
                    $routes[] = $name;
                }

                if (isset($item['submenu']) && is_array($item['submenu'])) {
                    $walk($item['submenu']);
                }
            }
        };

        $walk(config('adminlte.menu', []));

        return $routes;
    }

    private function returnsJson(\ReflectionType $type): bool
    {
        $names = $type instanceof \ReflectionUnionType
            ? array_map(static fn (\ReflectionNamedType $t): string => $t->getName(), $type->getTypes())
            : [$type->getName()];

        return in_array(JsonResponse::class, $names, true)
            || in_array('Illuminate\Http\JsonResponse', $names, true);
    }
}
