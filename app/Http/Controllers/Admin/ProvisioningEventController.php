<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HostingAccount;
use App\Models\ProvisioningEvent;
use App\Models\ServiceInstance;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProvisioningEventController extends Controller
{
    public function index(Request $request): View
    {
        $eventStatus = trim((string) $request->query('event_status'));

        $query = ProvisioningEvent::with('serviceInstance');

        if ($request->filled('event_type')) {
            $query->where('event_type', $request->query('event_type'));
        }
        if ($eventStatus !== '') {
            $query->where('event_status', $eventStatus);
        }

        $events = $query
            ->gridSort([
                'created_at' => 'created_at',
                'service' => 'service_instance_id',
                'event_type' => 'event_type',
                'event_status' => 'event_status',
            ])
            ->orderByDesc('created_at')->paginate(30)->withQueryString();

        // The Service Instances page is gone: resolve the owning hosting account
        // read-only, so rendering this list never creates a service row.
        $serviceHostingAccountIds = [];
        foreach ($events as $event) {
            if ($event->service_instance_id === null || $event->serviceInstance === null) {
                continue;
            }

            $hostingAccount = $this->hostingAccountForService($event->serviceInstance);

            if ($hostingAccount !== null) {
                $serviceHostingAccountIds[$event->id] = $hostingAccount->id;
            }
        }

        return view('admin.provisioning-events.index', compact('events', 'eventStatus', 'serviceHostingAccountIds'));
    }

    public function show(ProvisioningEvent $provisioningEvent): View
    {
        $provisioningEvent->load('serviceInstance');

        $linkedHostingAccount = $provisioningEvent->serviceInstance === null
            ? null
            : $this->hostingAccountForService($provisioningEvent->serviceInstance);

        return view('admin.provisioning-events.show', compact('provisioningEvent', 'linkedHostingAccount'));
    }

    /**
     * Resolve the hosting account a ServiceInstance belongs to without ever
     * creating one: order id first, then the HOST-<id> service tag. Orphans are
     * an accepted outcome and stay unlinked.
     */
    private function hostingAccountForService(ServiceInstance $serviceInstance): ?HostingAccount
    {
        if ($serviceInstance->order_id !== null) {
            $hostingAccount = HostingAccount::where('order_id', $serviceInstance->order_id)->first();

            if ($hostingAccount !== null) {
                return $hostingAccount;
            }
        }

        if (preg_match('/^HOST-(\d+)$/', (string) $serviceInstance->service_tag, $matches) === 1) {
            return HostingAccount::find((int) $matches[1]);
        }

        return null;
    }
}
