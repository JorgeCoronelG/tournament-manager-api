<?php

namespace App\Notifications;

use App\Models\Roster;
use App\Models\User;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Notifications\Notification;

/**
 * Aviso push al jugador cuando la liga autoriza su reingreso al torneo (Jorge, 22 dic 2026). Al recibirlo, la app
 * quita el aviso de baja de Mi QR.
 */
class RosterRejoinAuthorizedNotification extends Notification
{
    public function __construct(protected Roster $roster) {}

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
        $tournament = $this->roster->tournament;
        $tournamentName = $tournament === null ? 'el torneo' : $tournament->name;

        return [
            'title' => 'Tu reingreso fue autorizado',
            'body' => "Ya puedes volver a {$tournamentName}. Cualquier equipo del torneo puede invitarte.",
            'data' => ['type' => 'rejoin_authorized', 'registration_id' => $this->roster->registration_id],
        ];
    }
}
