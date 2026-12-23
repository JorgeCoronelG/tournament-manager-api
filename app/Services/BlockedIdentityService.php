<?php

namespace App\Services;

use App\Contracts\Services\BlockedIdentityServiceInterface;
use App\Core\Enum\Message;
use App\Exceptions\CustomErrorException;
use App\Models\BlockedIdentity;
use Symfony\Component\HttpFoundation\Response;

class BlockedIdentityService implements BlockedIdentityServiceInterface
{
    public function block(string $email, array $blocks): void
    {
        $hash = $this->hash($email);

        foreach ($blocks as $block) {
            BlockedIdentity::query()->create(['email_hash' => $hash, ...$block]);
        }
    }

    public function assertAllowed(string $email): void
    {
        if (BlockedIdentity::query()->where('email_hash', $this->hash($email))->exists()) {
            throw new CustomErrorException(Message::IDENTITY_BLOCKED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function hash(string $email): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($email)), config()->string('app.identity_hash_key'));
    }
}
