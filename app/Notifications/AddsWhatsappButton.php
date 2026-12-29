<?php

namespace App\Notifications;

use App\Helpers\WhatsappLink;
use App\Models\League;
use Illuminate\Notifications\Messages\MailMessage;

trait AddsWhatsappButton
{
    /**
     * Cierra el correo con el contacto de Velto: botón de WhatsApp si es un teléfono; si no, el contacto escrito.
     */
    private function addContact(MailMessage $mail, string $intro, string $contact, string $message): MailMessage
    {
        $chat = WhatsappLink::chat($contact);

        if ($chat === null) {
            return $mail->line("{$intro}, contacta a Velto: {$contact}");
        }

        $mail->line("{$intro}, contacta a Velto:")->action('Contactar por WhatsApp', WhatsappLink::withMessage($chat, $message));
        // Al pie del correo se lee el enlace corto, sin el mensaje codificado.
        $mail->viewData['displayableActionUrl'] = $chat;

        return $mail;
    }

    /**
     * «Hola, soy administrador de la liga Norte.»: sin repetir «liga» si el nombre ya empieza así.
     */
    private function whatsappGreeting(League $league): string
    {
        return 'Hola, soy administrador de la liga '.preg_replace('/^liga\s+/iu', '', $league->name).'.';
    }
}
