{{-- Server choice must agree with the product's primary module: the Service
     console follows the module that was sold, so a mismatched server would
     offer the wrong tools. Reads data-module / data-server-type off the two
     selects; purely advisory (the server repeats no rule here). --}}
<div class="col-md-6 d-flex align-items-end">
    <div class="alert alert-warning py-2 px-3 mb-0 d-none w-100" data-server-type-warning role="status">
        <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
        This server's type does not match the product's provisioning module. The Service console follows the product module.
    </div>
</div>

@push('js')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var product = document.querySelector('select[name="product_id"]');
            var server = document.querySelector('select[name="server_id"]');
            var warning = document.querySelector('[data-server-type-warning]');

            if (!product || !server || !warning) return;

            var sync = function () {
                var productOption = product.options[product.selectedIndex];
                var serverOption = server.options[server.selectedIndex];
                var module = productOption ? String(productOption.getAttribute('data-module') || '').split('|')[0].toLowerCase() : '';
                var type = serverOption ? String(serverOption.getAttribute('data-server-type') || '').toLowerCase() : '';
                var untyped = module === '' || module === 'manual' || module === 'custom';
                warning.classList.toggle('d-none', untyped || type === '' || module === type);
            };

            product.addEventListener('change', sync);
            server.addEventListener('change', sync);
            sync();
        });
    </script>
@endpush
