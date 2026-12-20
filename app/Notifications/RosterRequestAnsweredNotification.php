<?php

namespace App\Notifications;

use App\Models\Roster;
use App\Models\User;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Notifications\Notification;

/**
 * Aviso push al delegado cuando el jugador acepta o rechaza su solicitud (Jorge, 15 dic 2026, punto 7). Al tocarlo,
 * la app abre Mi equipo en ese equipo.
 */
class RosterRequestAnsweredNotification extends Notification
{
    public function __construct(protected Roster $roster, protected bool $accepted) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [ExpoPushChannel::class];
    }

    /**
     * @return array{title: string, body: string, data: array<string, mixed>}
     */
    public function toExpoPush(User $notifiable): array
    {
        $user = $this->roster->player?->user;
        $name = $user === null ? 'El jugador' : trim($user->first_name.' '.$user->last_name);
        $team = $this->roster->registration?->team;
        $teamName = $team === null ? 'tu equipo' : $team->name;

        return [
            'title' => $this->accepted ? 'Solicitud aceptada' : 'Solicitud rechazada',
            'body' => $this->accepted
                ? "{$name} ya es parte de {$teamName} con el dorsal {$this->roster->jersey_number}."
                : "{$name} rechazó tu solicitud para {$teamName}. Puedes enviar otra cuando quieras.",
            'data' => [
                'type' => $this->accepted ? 'roster_accepted' : 'roster_rejected',
                'registration_id' => $this->roster->registration_id,
                'roster_id' => $this->roster->id,
            ],
        ];
    }
}
