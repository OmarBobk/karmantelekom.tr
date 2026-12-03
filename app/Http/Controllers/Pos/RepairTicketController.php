<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Livewire\Backend\OperationalLocale;
use App\Livewire\Pos\PosLocale;
use App\Models\CustomerRepair;
use App\Models\Store;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * Internal 80 mm intake slip for a customer phone left at the branch. Not a fiscal receipt.
 */
class RepairTicketController extends Controller
{
    public function __invoke(Store $store, CustomerRepair $repair): View
    {
        PosLocale::apply();
        Gate::authorize('manageCustomerRepairs', $store);
        abort_unless($repair->store_id === $store->id, 404);

        $repair->load(['customer:id,name,phone,phone_normalized', 'receiver:id,name', 'store']);

        return view('pos.repair-ticket', [
            'store' => $store,
            'repair' => $repair,
            'locale' => OperationalLocale::resolve(),
            'textDirection' => OperationalLocale::direction(),
            'autoPrint' => request()->boolean('print'),
        ]);
    }
}
