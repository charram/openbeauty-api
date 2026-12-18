<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Support\BookingFlow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FinanceReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        BookingFlow::user($request, 'owner');
        $input = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'clinic_id' => ['nullable', 'integer', 'exists:clinics,id'],
        ]);
        $start = CarbonImmutable::parse($input['start'], 'Asia/Bangkok')->startOfDay();
        $end = CarbonImmutable::parse($input['end'], 'Asia/Bangkok')->startOfDay();
        abort_if($start->diffInDays($end) > 365, 422, 'report_period_too_long');
        $from = $start->utc()->format('Y-m-d H:i:s');
        $until = $end->addDay()->utc()->format('Y-m-d H:i:s');
        $clinic = isset($input['clinic_id']) ? (int) $input['clinic_id'] : null;

        $bank = Schema::hasTable('finance_orders') && Schema::hasTable('finance_bank_receipts')
            ? DB::table('finance_bank_receipts as receipt')
                ->join('finance_orders as orders', 'orders.id', '=', 'receipt.finance_order_id')
                ->where('orders.currency', 'THB') : null;
        $gateway = Schema::hasTable('finance_orders') && Schema::hasTable('finance_gateway_receipts')
            && Schema::hasTable('payment_gateway_sessions')
            ? DB::table('finance_gateway_receipts as receipt')
                ->join('payment_gateway_sessions as session', 'session.id', '=', 'receipt.session_id')
                ->join('finance_orders as orders', 'orders.id', '=', 'receipt.finance_order_id')
                ->where('session.mode', 'live')->where('receipt.currency', 'THB') : null;
        $payout = Schema::hasTable('finance_manual_clinic_payouts')
            ? DB::table('finance_manual_clinic_payouts as payout')
                ->whereIn('payout.status', ['transfer_recorded', 'clinic_confirmed_received']) : null;

        $sources = [
            'bank_received' => [$bank, 'orders.clinic_id', 'receipt.credited_at', 'receipt.amount_satang'],
            'gateway_captured' => [$gateway, 'orders.clinic_id', 'receipt.captured_at', 'receipt.amount_satang'],
            'gateway_bank_credit' => [$gateway, 'orders.clinic_id', 'receipt.settled_at', 'receipt.bank_credit_satang'],
            'clinic_transferred' => [$payout, 'payout.clinic_id', 'payout.transferred_at', 'payout.amount_satang'],
            'clinic_confirmed' => [$payout, 'payout.clinic_id', 'payout.confirmed_at', 'payout.amount_satang'],
        ];

        $totals = [];
        $byClinic = [];
        foreach ($sources as $metric => [$query, $clinicColumn, $dateColumn, $amountColumn]) {
            $totals[$metric] = $query === null ? null : 0;
            if ($query === null) continue;
            foreach ($this->aggregate($query, $clinicColumn, $dateColumn, $amountColumn, $clinic, $from, $until) as $group) {
                $id = (int) $group->clinic_id;
                $amount = (int) $group->amount;
                $totals[$metric] += $amount;
                $byClinic[$id][$metric] = $amount;
            }
        }

        ksort($byClinic);
        $names = DB::table('clinics')->whereIntegerInRaw('id', array_keys($byClinic))->pluck('name', 'id');
        $empty = array_map(static fn ($amount) => $amount === null ? null : 0, $totals);
        $rows = [];
        foreach ($byClinic as $id => $amounts) {
            $rows[] = [
                'clinic_id' => $id,
                'clinic_name' => $names->get($id),
                'amounts' => array_replace($empty, $amounts),
            ];
        }

        return response()->json(['success' => true, 'data' => [
            'start' => $input['start'], 'end' => $input['end'], 'clinic_id' => $clinic,
            'timezone' => 'Asia/Bangkok', 'currency' => 'THB',
            'totals' => $totals, 'rows' => $rows,
        ]])->header('Cache-Control', 'no-store, private');
    }

    private function aggregate(
        Builder $query,
        string $clinicColumn,
        string $dateColumn,
        string $amountColumn,
        ?int $clinic,
        string $from,
        string $until
    ): iterable {
        return (clone $query)
            ->where($dateColumn, '>=', $from)
            ->where($dateColumn, '<', $until)
            ->whereNotNull($amountColumn)
            ->when($clinic !== null, fn (Builder $scope) => $scope->where($clinicColumn, $clinic))
            ->select("$clinicColumn as clinic_id")
            ->selectRaw("SUM($amountColumn) AS amount")
            ->groupBy($clinicColumn)->get();
    }
}
