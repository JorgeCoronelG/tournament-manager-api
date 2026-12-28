<?php

namespace App\Notifications;

use App\Helpers\ShortDate;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class MatchesLeftWithoutRefereeNotification extends Notification
{
    /**
     * @param  Collection<int, GameMatch>  $matches
     */
    public function __construct(protected League $league, protected Collection $matches) {}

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
        $mail = (new MailMessage)
            ->subject("Partidos sin árbitro en {$this->league->name}")
            ->greeting("¡Hola, {$notifiable->first_name}!")
            ->line("Un árbitro de la liga {$this->league->name} eliminó su cuenta. Estos partidos se quedaron sin árbitro:");

        foreach ($this->matches as $match) {
            $home = $match->home?->team->name ?? 'Por definir';
            $away = $match->away?->team->name ?? 'Por definir';
            $date = $match->match_datetime === null
                ? 'sin fecha'
                : ShortDate::format($match->match_datetime).', '.$match->match_datetime->format('g:i a');

            $mail->line("- {$home} vs {$away} ({$match->tournament?->name}): {$date}");
        }

        return $mail->line('Asígnales otro árbitro desde el panel.');
    }
}
