<?php

namespace App\Console\Commands;

use App\Services\PresalesDocumentNotificationService;
use Illuminate\Console\Command;

class SendPresalesApprovalReminders extends Command
{
    protected $signature = 'presales:send-approval-reminders';

    protected $description = 'Ingatkan manager atas dokumen Presales yang tertahan dan eskalasi ke admin bila melewati SLA';

    public function handle(PresalesDocumentNotificationService $service): int
    {
        $result = $service->sendApprovalReminders();

        $this->info(sprintf(
            'Pengingat Presales: %d dokumen diingatkan, %d dokumen dieskalasi.',
            $result['reminded'],
            $result['escalated'],
        ));

        return self::SUCCESS;
    }
}
