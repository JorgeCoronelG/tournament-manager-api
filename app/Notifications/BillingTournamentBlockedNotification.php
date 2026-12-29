<?php

namespace App\Notifications;

use App\Data\Billing\BillingNoticeData;
use App\Models\League;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BillingTournamentBlockedNotification extends Notification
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
            ->subject($one ? "{$first->tournament->name} está suspendido por falta de pago" : "Torneos suspendidos en {$this->league->name}")
            ->greeting("¡Hola, {$notifiable->first_name}!")
            ->line($one
                ? "Desde hoy este torneo de la liga {$this->league->name} está suspendido porque su pago sigue pendiente:"
                : "Desde hoy estos torneos de la liga {$this->league->name} están suspendidos porque su pago sigue pendiente:");

        foreach ($this->notices as $notice) {
            $mail->line("- {$notice->tournament->name}, {$notice->dates()}: {$notice->amount()}");
        }

        $mail->line($one
                ? 'Puedes seguir viéndolo en el panel, pero no operarlo hasta que se regularice el pago.'
                : 'Puedes seguir viéndolos en el panel, pero no operarlos hasta que se regularice el pago.');

        return $this->addContact($mail, $one ? 'Para reactivarlo' : 'Para reactivarlos', $this->contact, $this->whatsappGreeting($this->league).' '.$this->request());
    }

    private function request(): string
    {
        $names = array_map(fn (BillingNoticeData $notice) => $notice->tournament->name, $this->notices);
        $count = count($names);

        if ($count === 1) {
            return "El torneo «{$names[0]}» está suspendido por pagos pendientes y quiero reactivarlo.";
        }

        $listed = $count === 2 ? implode(' y ', $names) : "{$names[0]}, {$names[1]} y ".($count - 2).' más';

        return "Tengo {$count} torneos suspendidos por pagos pendientes ({$listed}) y quiero reactivarlos.";
    }
}
