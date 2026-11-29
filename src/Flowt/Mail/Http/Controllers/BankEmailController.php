<?php

namespace Flowt\Mail\Http\Controllers;

use Flowt\Mail\Actions\ReviewBankEmail;
use Flowt\Mail\Exceptions\MailReviewRequired;
use Flowt\Mail\Http\MailInput;
use Flowt\Mail\Http\MailResource;
use Flowt\Mail\Models\BankEmail;
use Flowt\Transactions\Exceptions\TransactionRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\System\Http\Pagination;

class BankEmailController
{
    #[OA\Get(
        path: '/api/v1/flowt/mail/emails', operationId: 'flowtMailEmailIndex', summary: 'Listar correos propios, sin cuerpos salvo include=body, ordenados por alta descendente',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['pending', 'processing', 'processed', 'failed', 'needs_review', 'discarded'])),
            new OA\Parameter(name: 'include', in: 'query', description: 'body añade el cuerpo de cada correo, como en el detalle', schema: new OA\Schema(type: 'string', enum: ['body'])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25)),
        ],
        responses: [new OA\Response(response: 200, description: 'Correos propios', content: new OA\JsonContent(properties: [new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/FlowtBankEmail')), new OA\Property(property: 'meta', ref: '#/components/schemas/PaginationMeta')])), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 422, description: 'Filtros inválidos')],
    )]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['sometimes', 'string', Rule::in(BankEmail::STATUSES)], 'include' => ['sometimes', 'string', 'in:body'], 'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => Pagination::perPageRules()]);
        $body = ($data['include'] ?? null) === 'body';
        $query = BankEmail::query()->where('user_id', $request->user()->getAuthIdentifier());
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(Pagination::perPage($request));

        return response()->json(['data' => $page->getCollection()->map(fn (BankEmail $email): array => [...MailResource::email($email), ...($body ? ['body' => $email->body] : [])])->all(), 'meta' => Pagination::meta($page)])->header('Cache-Control', 'no-store');
    }

    #[OA\Get(
        path: '/api/v1/flowt/mail/emails/{email}', operationId: 'flowtMailEmailShow', summary: 'Consultar un correo propio con cuerpo y extracción para revisión',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        parameters: [new OA\Parameter(name: 'email', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Correo propio', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankEmailResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Correo inexistente o ajeno')],
    )]
    public function show(Request $request, string $email): JsonResponse
    {
        return $this->response($this->owned($request, $email));
    }

    #[OA\Post(
        path: '/api/v1/flowt/mail/emails/{email}/retry', operationId: 'flowtMailEmailRetry', summary: 'Reencolar un correo fallido para el siguiente sondeo (hasta tres nuevos intentos)',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        parameters: [new OA\Parameter(name: 'email', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Correo pendiente', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankEmailResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Correo inexistente o ajeno'), new OA\Response(response: 409, description: 'El correo no está fallido')],
    )]
    public function retry(Request $request, string $email, ReviewBankEmail $review): JsonResponse
    {
        return $this->response($review->retry((string) $request->user()->getAuthIdentifier(), $email));
    }

    #[OA\Post(
        path: '/api/v1/flowt/mail/emails/{email}/approve', operationId: 'flowtMailEmailApprove', summary: 'Aprobar con movimientos corregidos y contabilizarlos atómicamente',
        description: 'Solo needs_review; repetir sobre processed devuelve el mismo recibo. Las correcciones manuales no requieren que el importe siga presente en el cuerpo, que puede haber caducado. Sin cartera explícita, usa la suscripción inequívoca o la principal. Todos los movimientos y carteras son propios.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        parameters: [new OA\Parameter(name: 'email', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtMailApprovalInput')),
        responses: [new OA\Response(response: 200, description: 'Correo contabilizado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankEmailResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Correo inexistente o ajeno'), new OA\Response(response: 409, description: 'Estado incompatible'), new OA\Response(response: 422, description: 'Correcciones, categoría o cartera inválidas')],
    )]
    public function approve(Request $request, string $email, ReviewBankEmail $review): JsonResponse
    {
        $this->owned($request, $email);
        $data = $request->validate(MailInput::approvalRules());
        try {
            return $this->response($review->approve((string) $request->user()->getAuthIdentifier(), $email, $data['movements']));
        } catch (MailReviewRequired $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => ['movements' => [$exception->getMessage()]]], 422);
        } catch (TransactionRejected $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]]], $exception->status);
        }
    }

    #[OA\Post(
        path: '/api/v1/flowt/mail/emails/{email}/discard', operationId: 'flowtMailEmailDiscard', summary: 'Descartar un correo pendiente, fallido o en revisión sin contabilizar',
        security: [['sessionCookie' => []]], tags: ['Flowt · Correos'],
        parameters: [new OA\Parameter(name: 'email', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Correo descartado; repetición idempotente', content: new OA\JsonContent(ref: '#/components/schemas/FlowtBankEmailResponse')), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'), new OA\Response(response: 404, description: 'Correo inexistente o ajeno'), new OA\Response(response: 409, description: 'Estado incompatible')],
    )]
    public function discard(Request $request, string $email, ReviewBankEmail $review): JsonResponse
    {
        return $this->response($review->discard((string) $request->user()->getAuthIdentifier(), $email));
    }

    private function owned(Request $request, string $id): BankEmail
    {
        return BankEmail::query()->where('user_id', $request->user()->getAuthIdentifier())->whereKey($id)->firstOrFail();
    }

    private function response(BankEmail $email): JsonResponse
    {
        return response()->json(['data' => MailResource::email($email, true)])->header('Cache-Control', 'no-store');
    }
}
