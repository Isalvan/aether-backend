<?php

namespace Flowt\Reviews\Http\Controllers;

use Closure;
use Flowt\Reviews\ReviewRejected;
use Flowt\Reviews\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

/**
 * Revisión asistida de los movimientos que llegan por correo, como el `ReviewService` del Worker de Flowt: cola,
 * contexto con versión exacta, propuestas validadas, aplicación atómica, historial, reversión, preguntas al usuario,
 * reglas categoría → cartera y la edición manual que la revisión respeta.
 *
 * Los rechazos de negocio responden {message, reason, errors}: 404 si no existe, 409 si hay un conflicto de versión,
 * configuración, operación o revisión cerrada, y 422 si la propuesta no es válida.
 */
class ReviewController
{
    public function __construct(private ReviewService $reviews) {}

    #[OA\Get(path: '/api/v1/flowt/reviews/pending', operationId: 'flowtReviewsPending', summary: 'Movimientos pendientes de revisión',
        description: 'Revisiones abiertas cuyo reintento ya toca, de la más antigua a la más nueva. Sigue next_cursor aunque la página venga vacía.',
        tags: ['Flowt · Revisión'], parameters: [
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50)),
            new OA\Parameter(name: 'cursor', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ], responses: [new OA\Response(response: 200, description: 'Página {items, next_cursor}')])]
    public function pending(Request $request): JsonResponse
    {
        $page = $this->page($request);

        return $this->run(fn () => $this->reviews->pending($this->userId($request), $page['limit'], $page['cursor']));
    }

    #[OA\Get(path: '/api/v1/flowt/transactions/{transaction}/review', operationId: 'flowtReviewContext', summary: 'Contexto de revisión de un movimiento',
        description: 'El movimiento, su versión exacta (expected_version), los campos bloqueados por decisiones manuales, el estado de la revisión y el correo del que salió.',
        tags: ['Flowt · Revisión'], parameters: [new OA\Parameter(name: 'transaction', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Contexto'), new OA\Response(response: 404, description: 'Sin movimiento o sin revisión')])]
    public function context(Request $request, string $transaction): JsonResponse
    {
        return $this->run(fn () => $this->reviews->context($this->userId($request), $transaction));
    }

    #[OA\Get(path: '/api/v1/flowt/reviews/configuration', operationId: 'flowtReviewConfiguration', summary: 'Configuración para revisar',
        description: 'Revisión de la configuración (configuration_revision), reglas categoría → cartera, categorías, carteras activas y suscripciones.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Configuración')])]
    public function configuration(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->reviews->configuration($this->userId($request)));
    }

    #[OA\Get(path: '/api/v1/flowt/reviews/related', operationId: 'flowtReviewRelated', summary: 'Movimientos de un intervalo',
        description: 'Movimientos contabilizados en [start_date, end_date), instantes ISO 8601 con zona. Como mucho 400 días.',
        tags: ['Flowt · Revisión'], parameters: [
            new OA\Parameter(name: 'start_date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'end_date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50)),
            new OA\Parameter(name: 'cursor', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ], responses: [new OA\Response(response: 200, description: 'Página {items, next_cursor}')])]
    public function related(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'], 'end_date' => ['required', 'date', 'after:start_date'],
        ]);
        if (strtotime($data['end_date']) - strtotime($data['start_date']) > 400 * 86400) {
            return $this->invalid('end_date', 'El intervalo no puede superar 400 días.');
        }
        $page = $this->page($request, 50);

        return $this->run(fn () => $this->reviews->related($this->userId($request), $data['start_date'], $data['end_date'], $page['limit'], $page['cursor']));
    }

    #[OA\Post(path: '/api/v1/flowt/transactions/{transaction}/review/preview', operationId: 'flowtReviewPreview', summary: 'Validar una propuesta sin guardar',
        description: 'Valida la propuesta {expected_version, configuration_revision, operation_id, reason, evidence?, name?, category_id?, subscription_id?, new_subscription?} y devuelve sus efectos.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Efectos'), new OA\Response(response: 409, description: 'Conflicto'), new OA\Response(response: 422, description: 'Propuesta no válida')])]
    public function preview(Request $request, string $transaction): JsonResponse
    {
        $proposal = $this->proposal($request);

        return $proposal instanceof JsonResponse ? $proposal
            : $this->run(fn () => $this->reviews->preview($this->userId($request), $transaction, $proposal));
    }

    #[OA\Post(path: '/api/v1/flowt/transactions/{transaction}/review', operationId: 'flowtReviewApply', summary: 'Aplicar una revisión',
        description: 'Aplica la propuesta de forma atómica con auditoría. Reintentar con el mismo operation_id y los mismos datos devuelve el mismo resultado.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Aplicada'), new OA\Response(response: 409, description: 'Conflicto'), new OA\Response(response: 422, description: 'Propuesta no válida')])]
    public function apply(Request $request, string $transaction): JsonResponse
    {
        $proposal = $this->proposal($request);

        return $proposal instanceof JsonResponse ? $proposal
            : $this->run(fn () => $this->reviews->apply($this->user($request), $transaction, $proposal));
    }

    #[OA\Get(path: '/api/v1/flowt/reviews/history', operationId: 'flowtReviewHistory', summary: 'Historial de revisiones automáticas',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Página {items, next_cursor}')])]
    public function history(Request $request): JsonResponse
    {
        $page = $this->page($request);

        return $this->run(fn () => $this->reviews->history($this->userId($request), $page['limit'], $page['cursor']));
    }

    #[OA\Post(path: '/api/v1/flowt/reviews/{review}/revert', operationId: 'flowtReviewRevert', summary: 'Deshacer una revisión',
        description: 'Deshace solo los efectos de esa revisión y protege los campos devueltos. 409 si hay cambios posteriores.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Deshecha'), new OA\Response(response: 409, description: 'Cambios posteriores')])]
    public function revert(Request $request, string $review): JsonResponse
    {
        return $this->run(fn () => $this->reviews->revert($this->user($request), $review));
    }

    #[OA\Post(path: '/api/v1/flowt/transactions/{transaction}/review/defer', operationId: 'flowtReviewDefer', summary: 'Aplazar una revisión',
        description: 'Falta evidencia o falló algo: reintento con espera creciente; al tercer intento pasa a needs_user_input.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Aplazada')])]
    public function defer(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required', 'in:waiting_evidence,retryable_error'], 'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->run(fn () => $this->reviews->defer($this->userId($request), $transaction, $data['state'], $data['reason']));
    }

    #[OA\Get(path: '/api/v1/flowt/reviews/questions', operationId: 'flowtReviewQuestions', summary: 'Preguntas abiertas y errores',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: '{items, errors}')])]
    public function questions(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->reviews->questions($this->userId($request)));
    }

    #[OA\Post(path: '/api/v1/flowt/reviews/questions', operationId: 'flowtReviewAsk', summary: 'Guardar una pregunta para el usuario',
        description: 'Una pregunta agrupada por question_id (idempotente): las revisiones afectadas esperan la respuesta.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Guardada')])]
    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'string', 'max:200'], 'question' => ['required', 'string', 'max:2000'],
            'transaction_ids' => ['required', 'array', 'min:1', 'max:20'], 'transaction_ids.*' => ['required', 'uuid', 'distinct'],
        ]);

        return $this->run(fn () => $this->reviews->ask($this->userId($request), $data['question_id'], array_values($data['transaction_ids']), $data['question']));
    }

    #[OA\Post(path: '/api/v1/flowt/reviews/questions/answer', operationId: 'flowtReviewAnswer', summary: 'Responder una pregunta',
        description: 'Guarda la respuesta del usuario (question_id es el id de la pregunta o el que dio quien la hizo) y reabre solo sus revisiones.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: 'Resuelta')])]
    public function answer(Request $request): JsonResponse
    {
        $data = $request->validate(['question_id' => ['required', 'string', 'max:200'], 'answer' => ['required', 'string', 'max:3000']]);

        return $this->run(fn () => $this->reviews->answer($this->userId($request), $data['question_id'], $data['answer']));
    }

    #[OA\Put(path: '/api/v1/flowt/reviews/category-wallets/{category}', operationId: 'flowtReviewCategoryWallet', summary: 'Cartera que paga una categoría de gasto',
        description: 'Desde ahora los gastos de la categoría salen de esa cartera; wallet_id null o ausente quita la regla. Los gastos pasados no se mueven.',
        tags: ['Flowt · Revisión'], responses: [new OA\Response(response: 200, description: '{category_wallets, revision}')])]
    public function categoryWallet(Request $request, string $category): JsonResponse
    {
        $data = $request->validate(['wallet_id' => ['sometimes', 'nullable', 'uuid']]);

        return $this->run(fn () => $this->reviews->setCategoryWallet($this->userId($request), $category, $data['wallet_id'] ?? null));
    }

    #[OA\Post(path: '/api/v1/flowt/transactions/{transaction}/edit', operationId: 'flowtTransactionEdit', summary: 'Editar nombre, categoría o cartera como decisión del usuario',
        description: 'La revisión automática no pisará lo editado. Cambiar la categoría de un gasto lo lleva a la cartera de esa categoría, salvo que su cartera se eligiera a mano.',
        tags: ['Flowt · Movimientos'], responses: [new OA\Response(response: 200, description: '{transaction_id, changes}')])]
    public function edit(Request $request, string $transaction): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:200'], 'category_id' => ['sometimes', 'uuid'], 'wallet_id' => ['sometimes', 'uuid'],
        ]);
        if ($data === []) {
            return $this->invalid('name', 'Indica el nombre, la categoría o la cartera.');
        }

        return $this->run(fn () => $this->reviews->edit($this->userId($request), $transaction, $data['name'] ?? null, $data['category_id'] ?? null, $data['wallet_id'] ?? null));
    }

    /** @return array<string, mixed>|JsonResponse */
    private function proposal(Request $request): array|JsonResponse
    {
        $proposal = $request->input('proposal');

        return is_array($proposal) && ! array_is_list($proposal) ? $proposal : $this->invalid('proposal', 'Falta la propuesta.');
    }

    /** @return array{limit: int, cursor: string|null} */
    private function page(Request $request, int $default = 20): array
    {
        $data = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:50'], 'cursor' => ['sometimes', 'uuid']]);

        return ['limit' => (int) ($data['limit'] ?? $default), 'cursor' => isset($data['cursor']) ? strtolower($data['cursor']) : null];
    }

    /** @param Closure(): mixed $action */
    private function run(Closure $action): JsonResponse
    {
        try {
            return response()->json(['data' => $action()]);
        } catch (ReviewRejected $rejected) {
            return response()->json([
                'message' => $rejected->getMessage(), 'reason' => $rejected->reason,
                'errors' => [$rejected->field => [$rejected->getMessage()]],
            ], $rejected->status());
        }
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()->getAuthIdentifier();
    }
}
