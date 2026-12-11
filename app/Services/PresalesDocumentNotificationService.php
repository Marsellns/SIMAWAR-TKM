<?php

namespace App\Services;

use App\Models\DocumentApproval;
use App\Models\DocumentCirculation;
use App\Models\User;
use App\Notifications\PresalesApprovalReminderNotification;
use App\Notifications\PresalesDocumentRejectedNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class PresalesDocumentNotificationService
{
    /**
     * Remind the managers of documents that have waited too long at their
     * approval step, and escalate to admins after the escalation threshold.
     * Each document/step is notified at most once per calendar day.
     *
     * @return array{reminded: int, escalated: int}
     */
    public function sendApprovalReminders(?CarbonInterface $now = null): array
    {
        $timezone = (string) config('notifications.timezone', 'Asia/Jakarta');
        $now = CarbonImmutable::instance($now ?? now())->timezone($timezone);
        $reminderDays = max(1, (int) config('notifications.presales_reminder_days', 2));
        $escalationDays = max($reminderDays, (int) config('notifications.presales_escalation_days', 5));
        $result = ['reminded' => 0, 'escalated' => 0];

        $documents = DocumentCirculation::query()
            ->whereIn('status', ['Pending', 'In Progress'])
            ->whereBetween('current_step', [2, 5])
            ->addSelect(['document_circulations.*', 'waiting_since' => DocumentApproval::query()
                ->select('acted_at')
                ->whereColumn('document_id', 'document_circulations.id')
                ->whereNotNull('acted_at')
                ->orderByDesc('acted_at')
                ->limit(1)])
            ->get();

        foreach ($documents as $document) {
            $since = ($document->waiting_since
                ? CarbonImmutable::parse($document->waiting_since)
                : CarbonImmutable::instance($document->created_at))->timezone($timezone);
            $days = self::businessDaysBetween($since, $now);
            if ($days < $reminderDays) {
                continue;
            }

            $step = (int) $document->current_step;
            $dedupKey = sprintf('presales-sla:%d:%d:%s', $document->id, $step, $now->format('Y-m-d'));
            // Relative TTL: an absolute expiry based on $now is already in the
            // past when $now is not the real clock, and Cache::add then refuses.
            if (! Cache::add($dedupKey, true, 2 * 86400)) {
                continue;
            }

            $escalated = $days >= $escalationDays;
            $recipients = $this->stepManagers($step);
            if ($escalated) {
                $recipients = $recipients->merge($this->approvedUsersWithRoles(['admin']))->unique('id');
            }
            if ($recipients->isEmpty()) {
                Cache::forget($dedupKey);
                continue;
            }

            $recipients->each(fn (User $user) => $user->notify(
                new PresalesApprovalReminderNotification($document, $days, $escalated)
            ));
            $result[$escalated ? 'escalated' : 'reminded']++;
        }

        return $result;
    }

    /**
     * Count weekdays after the start date up to and including the end date,
     * e.g. Friday → Tuesday is two business days (Monday, Tuesday).
     */
    public static function businessDaysBetween(CarbonInterface $start, CarbonInterface $end): int
    {
        $day = CarbonImmutable::instance($start)->startOfDay()->addDay();
        $last = CarbonImmutable::instance($end)->startOfDay();
        $count = 0;
        while ($day <= $last) {
            if (! $day->isWeekend()) {
                $count++;
            }
            $day = $day->addDay();
        }

        return $count;
    }

    /** @return Collection<int, User> */
    private function stepManagers(int $step): Collection
    {
        $roles = array_keys(array_filter(
            DocumentCirculation::ROLE_TO_STEP,
            fn (int $roleStep): bool => $roleStep === $step,
        ));

        return $this->approvedUsersWithRoles($roles);
    }

    /** @return Collection<int, User> */
    private function approvedUsersWithRoles(array $roles): Collection
    {
        return User::query()
            ->where('account_status', 'approved')
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $roles))
            ->get();
    }

    /**
     * Notify everyone who needs visibility of a rejected Presales document.
     * The actor is intentionally excluded because they already performed the
     * rejection; each recipient receives a link to the same document detail.
     */
    public function sendRejectionReminder(
        DocumentCirculation $document,
        DocumentApproval $rejection,
        User $actor,
    ): void {
        $managerRoleNames = array_keys(DocumentCirculation::ROLE_TO_STEP);

        $managerIds = User::query()
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $managerRoleNames))
            ->pluck('id');

        $recipientIds = $managerIds
            ->push($document->uploaded_by)
            ->filter()
            ->unique()
            ->reject(fn ($id) => (string) $id === (string) $actor->getKey());

        User::query()
            ->whereKey($recipientIds)
            ->get()
            ->each(fn (User $recipient) => $recipient->notify(
                new PresalesDocumentRejectedNotification($document, $rejection)
            ));
    }
}
