<?php

namespace Paymenter\Extensions\Servers\Wizarr;

/** A media server's account and invitation operations used by Paywarr. */
interface MediaAccessClient
{
    public function status(): array;

    public function servers(): array;

    public function libraries(): array;

    public function invitations(): array;

    public function users(): array;

    public function createInvitation(array $payload): array;

    public function deleteInvitation(int $id): void;

    public function deleteUser(int $id): void;

    public function disableUser(int $id): string;

    public function enableUser(int $id): string;

    public function createPasswordReset(int $userId): array;
}
