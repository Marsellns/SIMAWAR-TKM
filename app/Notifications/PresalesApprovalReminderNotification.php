<?php

namespace App\Notifications;

use App\Models\DocumentCirculation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Pengingat dokumen Presales yang tertahan pada satu tahap approval.
 * Teks notifikasi tetap berbahasa Indonesia sesuai konvensi SIMAWAR.
 */
class PresalesApprovalReminderNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly DocumentCirculation $document,
        private readonly int $businessDays,
        private readonly bool $escalated,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $step = (int) $this->document->current_step;
        $stepName = DocumentCirculation::STEPS[$step] ?? 'tahap '.$step;

        return [
            'type' => $this->escalated ? 'presales_approval_escalation' : 'presales_approval_reminder',
            'title' => $this->escalated ? 'Eskalasi approval Presales' : 'Pengingat approval Presales',
            'message' => sprintf(
                '%s menunggu approval %s selama %d hari kerja.%s',
                $this->document->document_title,
                $stepName,
                $this->businessDays,
                $this->escalated ? ' Mohon tindak lanjut agar dokumen tidak tertahan.' : ''
            ),
            'document_id' => $this->document->id,
            'document_title' => $this->document->document_title,
            'document_number' => $this->document->document_number,
            'approval_step' => $step,
            'waiting_business_days' => $this->businessDays,
            'url' => route('presales.show', $this->document),
        ];
    }
}
