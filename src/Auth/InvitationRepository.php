<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\HttpException;
use App\Support\Str;
use PDO;

final class InvitationRepository
{
    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /** @return array<string,mixed> */
    public function findActiveByToken(string $inviteToken, bool $forUpdate = false): array
    {
        $sql = "SELECT id, invite_id, invitee_name, email, role FROM invitations WHERE invite_token_hash = :token_hash AND status = 'pending' AND expires_at > UTC_TIMESTAMP() LIMIT 1";
        $stmt = $this->pdo->prepare($sql . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->execute([':token_hash' => Str::hashSha256($inviteToken)]);
        $invitation = $stmt->fetch();

        if (!$invitation) {
            throw new HttpException(404, 'NOT_FOUND', 'Invitation not found or expired');
        }

        return $invitation;
    }

    public function markAccepted(int $invitationRowId, int $userId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE invitations
             SET status = 'accepted', accepted_by_user_id = :user_id, accepted_at = UTC_TIMESTAMP()
             WHERE id = :id AND status = 'pending' AND expires_at > UTC_TIMESTAMP()"
        );
        $stmt->execute([
            ':id' => $invitationRowId,
            ':user_id' => $userId,
        ]);
        if ($stmt->rowCount() !== 1) {
            throw new HttpException(404, 'NOT_FOUND', 'Invitation not found or expired');
        }
    }
}
