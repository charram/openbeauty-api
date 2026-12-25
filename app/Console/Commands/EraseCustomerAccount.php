<?php

namespace App\Console\Commands;

use App\Support\AccountErasure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class EraseCustomerAccount extends Command
{
    protected $signature = 'account-erasure:execute {id : Reviewed erasure request ID} {--confirm= : Must equal DELETE-REQUEST-ID}';
    protected $description = 'Delete an eligible reviewed customer in maintenance mode; no financial records are deleted';

    public function handle(AccountErasure $service): int
    {
        $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!$id || $this->option('confirm') !== 'DELETE-REQUEST-'.$id || !app()->isDownForMaintenance()) {
            $this->error('Maintenance mode and explicit request confirmation are required.');
            return self::FAILURE;
        }
        $row = DB::table('account_erasure_requests')->find($id);
        if (!$row) { $this->error('Request not found.'); return self::FAILURE; }
        if ($row->status === 'completed' && $row->user_id === null) {
            $this->info('Already completed.'); return self::SUCCESS;
        }
        $user = $row->user_id ? DB::table('users')->find($row->user_id) : null;
        $plan = $service->inspect($row, $user);
        if ($plan['blockers'] !== []) {
            $this->error(implode(PHP_EOL, $plan['blockers']));
            return self::FAILURE;
        }
        try { $service->execute($id, true); }
        catch (\Throwable $e) {
            // Do not print tokens, phone numbers or provider response bodies.
            $this->error('Deletion not confirmed; keep maintenance mode and reconcile any external effects before retrying.');
            return self::FAILURE;
        }
        $this->info('Account deleted; request completed.');
        return self::SUCCESS;
    }
}
