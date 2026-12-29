<?php

namespace App\Helpers;

/**
 * Enlace a un chat de WhatsApp con el mensaje escrito. Mismas reglas que el panel (`billing-access/whatsapp.ts`).
 */
class WhatsappLink
{
    /**
     * null si el contacto no es un teléfono (p. ej. un correo). Con 10 dígitos se asume de México.
     */
    public static function chat(?string $contact): ?string
    {
        $contact = trim((string) $contact);
        $digits = (string) preg_replace('/\D/', '', $contact);

        if (preg_match('/^\+?[\d\s()-]+$/', $contact) !== 1 || strlen($digits) < 10) {
            return null;
        }

        return 'https://wa.me/'.(strlen($digits) === 10 ? '52' : '').$digits;
    }

    public static function withMessage(string $chat, string $message): string
    {
        return $chat.'?text='.rawurlencode($message);
    }
}
