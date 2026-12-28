<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Se envía al correo original (Notification::route), que ya no está en la base. Solo menciona los datos que la persona
 * tenía guardados, y los pagos solo a quien fue administrador de liga.
 */
class AccountDeletedNotification extends Notification
{
    /**
     * @param  list<string>  $erased  Datos opcionales que tenía y se borraron, p. ej. «teléfono» o «foto»
     */
    public function __construct(protected string $firstName, protected array $erased = [], protected bool $wasLeagueAdmin = false) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config()->string('app.name');
        $erased = implode(', ', ['nombre', 'correo', ...$this->erased]).' y datos de acceso';
        $kept = $this->wasLeagueAdmin
            ? 'el historial de los torneos, los pagos de las ligas y las sanciones vigentes'
            : 'el historial de los torneos y las sanciones vigentes';

        return (new MailMessage)
            ->subject("Tu cuenta de {$app} fue eliminada")
            ->greeting($this->firstName === '' ? '¡Hola!' : "¡Hola, {$this->firstName}!")
            ->line("Tu cuenta de {$app} fue eliminada y ya no puedes iniciar sesión con ella.")
            ->line("Borramos tu {$erased}.")
            ->line("Conservamos solo lo necesario para {$kept}, sin esos datos.")
            ->line('Esta acción no se puede deshacer.');
    }
}
