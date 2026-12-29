<?php

namespace App\Notifications;

use App\Data\Billing\BillingNoticeData;
use App\Helpers\LongDate;
use App\Models\League;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BillingUpcomingNotification extends Notification
{
    /**
     * @param  non-empty-list<BillingNoticeData>  $notices
     */
    public function __construct(protected League $league, public readonly array $notices) {}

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
        $date = LongDate::format($first->period->startsOn);

        $mail = (new MailMessage)
            ->subject($one ? "Próximo cobro de {$first->tournament->name}" : "Próximos cobros en {$this->league->name}")
            ->greeting("¡Hola, {$notifiable->first_name}!")
            ->line($one
                ? "El {$date} empieza un nuevo periodo de cobro en la liga {$this->league->name}:"
                : "El {$date} empieza un nuevo periodo de cobro para estos torneos de la liga {$this->league->name}:");

        foreach ($this->notices as $notice) {
            $discount = $notice->discount();
            $detail = $discount === null ? '' : " (precio de lista {$notice->listPrice()}; descuento: {$discount})";

            $mail->line("- {$notice->tournament->name}, {$notice->dates()}: {$notice->amount()}{$detail}");
        }

        return $mail
            ->line('Se cobra por mes iniciado. Si el torneo termina antes de esa fecha, este cobro no se genera.')
            ->line('Por ahora no tienes que hacer nada; es solo un aviso.');
    }
}
