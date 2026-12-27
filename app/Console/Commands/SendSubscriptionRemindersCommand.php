<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Billing\Services\SystemMailerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SendSubscriptionRemindersCommand extends Command
{
    protected $signature = 'hams:send-subscription-reminders';
    protected $description = 'Send subscription encouragement emails to all unsubscribed non-superadmin users';

    public function handle(SystemMailerService $mailer): int
    {
        $subscribedTenantIds = DB::table('subscriptions')
            ->whereIn('status', ['active', 'trialing'])
            ->pluck('tenant_id')
            ->all();

        $users = DB::table('users')
            ->where('is_super_admin', false)
            ->whereNotIn('primary_tenant_id', $subscribedTenantIds ?: [0])
            ->get();

        foreach ($users as $u) {
            if (!empty($u->email)) {
                $mailer->sendSubscriptionEncouragementEmail($u->email, $u->name);
            }
        }

        $this->info("Sent subscription encouragement emails to {$users->count()} unsubscribed user(s).");

        return self::SUCCESS;
    }
}
