<?php

namespace Flowt\Mail\Actions;

use Flowt\Mail\Models\BankEmail;
use Illuminate\Support\Facades\DB;
use Platform\Identity\Models\User;
use Platform\Realtime\Actions\NotifyChange;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ReviewBankEmail
{
    public function __construct(private PostMailMovements $post, private NotifyChange $notify) {}

    /** @param list<array<string, mixed>> $movements */
    public function approve(string $userId, string $id, array $movements): BankEmail
    {
        return DB::transaction(function () use ($userId, $id, $movements): BankEmail {
            User::query()->whereKey($userId)->lock('FOR NO KEY UPDATE')->firstOrFail();
            $email = $this->find($userId, $id);
            if ($email->status === 'processed') {
                return $email;
            }
            if ($email->status !== 'needs_review') {
                throw new ConflictHttpException('Solo se pueden aprobar correos pendientes de revisión.');
            }
            $this->post->execute($email, $movements, true);

            return $email;
        });
    }

    public function discard(string $userId, string $id): BankEmail
    {
        return DB::transaction(function () use ($userId, $id): BankEmail {
            $email = $this->find($userId, $id);
            if ($email->status === 'discarded') {
                return $email;
            }
            if (! in_array($email->status, ['needs_review', 'failed', 'pending'], true)) {
                throw new ConflictHttpException('Este correo no se puede descartar en su estado actual.');
            }
            $email->update(['status' => 'discarded', 'error_reason' => null]);
            $this->notify->execute($userId, 'flowt', 'bank_emails', 'discarded', [$id]);

            return $email;
        });
    }

    public function retry(string $userId, string $id): BankEmail
    {
        return DB::transaction(function () use ($userId, $id): BankEmail {
            $email = $this->find($userId, $id);
            if ($email->status !== 'failed') {
                throw new ConflictHttpException('Solo se pueden reintentar correos fallidos.');
            }
            // El reintento explícito abre una nueva tanda limitada; se ejecuta en el siguiente sondeo.
            $email->update(['status' => 'pending', 'attempts' => 0, 'error_reason' => null, 'processing_token' => null, 'processing_started_at' => null]);
            $this->notify->execute($userId, 'flowt', 'bank_emails', 'pending', [$id]);

            return $email;
        });
    }

    private function find(string $userId, string $id): BankEmail
    {
        return BankEmail::query()->where('user_id', $userId)->whereKey($id)->lockForUpdate()->firstOrFail();
    }
}
