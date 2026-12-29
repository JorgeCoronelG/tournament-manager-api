<?php

namespace App\Notifications;

use App\Data\Billing\BillingNoticeData;
use App\Helpers\LongDate;
use App\Models\League;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BillingGraceStartedNotification extends Notification
{
    use AddsWhatsappButton;

    /**
     * @param  non-empty-list<BillingNoticeData>  $notices
     */
    public function __construct(protected League $league, public readonly array $notices, protected string $contact) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @param  User  $notifiable
     */
    public function toMail(object $notifiable): MailMessage
    {
        $first = $this->notices[0];
        $one = count($this->notices) === 1;

        $mail = (new MailMessage)
            ->subject($one ? "Pago pendiente de {$first->tournament->name}" : "Pagos pendientes en {$this->league->name}")
            ->greeting("¡Hola, {$notifiable->first_name}!")
            ->line("Hoy empezó un nuevo periodo de cobro en la liga {$this->league->name} y su pago está pendiente:");

        foreach ($this->notices as $notice) {
            $mail->line("- {$notice->tournament->name}, {$notice->dates()}: {$notice->amount()}. {$this->deadline($notice)}");
        }

        $mail->line('Si ya hiciste el pago, puedes ignorar este aviso.');

        return $this->addContact($mail, 'Para pagar o resolver dudas', $this->contact, $this->whatsappGreeting($this->league).' '.$this->request());
    }

    private function request(): string
    {
        $count = count($this->notices);
        $first = $this->notices[0];

        if ($count > 1) {
            return "Tengo {$count} torneos con pagos pendientes y quiero regularizarlos.";
        }

        return $first->suspended || $first->blockedFrom === null
            ? "El torneo «{$first->tournament->name}» está suspendido por pagos pendientes y quiero reactivarlo."
            : "El torneo «{$first->tournament->name}» tiene pagos pendientes y se bloqueará el ".LongDate::format($first->blockedFrom).'. Quiero regularizarlos.';
    }

    private function deadline(BillingNoticeData $notice): string
    {
        // Debe un periodo anterior: ya no hay fecha límite que anunciar.
        if ($notice->suspended || $notice->blockedFrom === null) {
            return 'El torneo ya está suspendido por un periodo anterior sin pagar.';
        }

        $lastDay = LongDate::format($notice->blockedFrom->subDay());

        return "Puedes pagarlo hasta el {$lastDay}; si sigue pendiente, el torneo se suspende el ".LongDate::format($notice->blockedFrom).'.';
    }
}
