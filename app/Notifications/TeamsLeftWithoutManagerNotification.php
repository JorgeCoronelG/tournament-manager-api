<?php

namespace App\Notifications;

use App\Models\League;
use App\Models\Team;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

class TeamsLeftWithoutManagerNotification extends Notification
{
    /**
     * @param  Collection<int, Team>  $teams
     */
    public function __construct(protected League $league, protected Collection $teams) {}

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
        $names = $this->teams->pluck('name')->implode(', ');
        $one = $this->teams->count() === 1;

        return (new MailMessage)
            ->subject($one ? "{$names} se quedó sin delegado" : "Equipos sin delegado en {$this->league->name}")
            ->greeting("¡Hola, {$notifiable->first_name}!")
            ->line("El delegado de {$names}, de la liga {$this->league->name}, eliminó su cuenta.")
            ->line($one ? 'Asigna un nuevo delegado al equipo desde el panel.' : 'Asigna un nuevo delegado a cada equipo desde el panel.');
    }
}
