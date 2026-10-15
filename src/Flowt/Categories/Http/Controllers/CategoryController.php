<?php

namespace Flowt\Categories\Http\Controllers;

use Closure;
use Flowt\Categories\Actions\CreateCategory;
use Flowt\Categories\Actions\DeleteCategory;
use Flowt\Categories\Actions\UpdateCategory;
use Flowt\Categories\Exceptions\CategoryException;
use Flowt\Categories\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Platform\Identity\Models\User;

#[OA\Tag(name: 'Flowt · Categorías', description: 'Categorías del sistema y de la cuenta')]
class CategoryController
{
    #[OA\Get(path: '/api/v1/flowt/categories', operationId: 'flowtCategoriesIndex', summary: 'Listar categorías del sistema y propias', tags: ['Flowt · Categorías'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'kind', in: 'query', schema: new OA\Schema(type: 'string', enum: ['expense', 'income']))], responses: [new OA\Response(response: 200, description: 'Categorías visibles', content: new OA\JsonContent(ref: '#/components/schemas/FlowtCategoryList')), new OA\Response(response: 422, description: 'Filtro inválido'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['sometimes', Rule::in(['expense', 'income'])]], ['kind.in' => 'El tipo debe ser expense o income.']);
        /** @var User $user */
        $user = $request->user();
        $categories = Category::query()->visibleTo($user->id)
            ->when(isset($data['kind']), fn ($query) => $query->whereIn('kind', [$data['kind'], 'both']))
            ->orderByRaw('user_id IS NOT NULL')->orderBy('label')->orderBy('id')->get();

        return response()->json(['data' => $categories->map(fn (Category $category): array => $this->payload($category))->all()]);
    }

    #[OA\Post(path: '/api/v1/flowt/categories', operationId: 'flowtCategoriesStore', summary: 'Crear una categoría propia', tags: ['Flowt · Categorías'], security: [['sessionCookie' => []]], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtCategoryCreate')), responses: [new OA\Response(response: 201, description: 'Categoría creada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtCategoryResponse')), new OA\Response(response: 422, description: 'Datos inválidos, etiqueta duplicada o límite'), new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt')])]
    public function store(Request $request, CreateCategory $create): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validate($request, false);

        return $this->respond(fn (): JsonResponse => response()->json(['data' => $this->payload($create->execute($user, $data))], 201));
    }

    #[OA\Patch(path: '/api/v1/flowt/categories/{category}', operationId: 'flowtCategoriesUpdate', summary: 'Editar una categoría propia', description: 'El tipo solo cambia si ningún movimiento la usa.', tags: ['Flowt · Categorías'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'category', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/FlowtCategoryUpdate')), responses: [new OA\Response(response: 200, description: 'Categoría actualizada', content: new OA\JsonContent(ref: '#/components/schemas/FlowtCategoryResponse')), new OA\Response(response: 403, description: 'Sin acceso o categoría del sistema'), new OA\Response(response: 404, description: 'Categoría no encontrada'), new OA\Response(response: 422, description: 'Datos inválidos o tipo usado'), new OA\Response(response: 401, description: 'Sin sesión')])]
    public function update(Request $request, string $category, UpdateCategory $update): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($request, $user, $category, $update): JsonResponse {
            $this->checkEditable($user, $category);
            $data = $this->validate($request, true);

            return response()->json(['data' => $this->payload($update->execute($user, $category, $data))]);
        });
    }

    #[OA\Delete(path: '/api/v1/flowt/categories/{category}', operationId: 'flowtCategoriesDelete', summary: 'Eliminar una categoría propia conservando su historia', tags: ['Flowt · Categorías'], security: [['sessionCookie' => []]], parameters: [new OA\Parameter(name: 'category', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))], responses: [new OA\Response(response: 204, description: 'Categoría eliminada'), new OA\Response(response: 403, description: 'Sin acceso o categoría del sistema'), new OA\Response(response: 404, description: 'Categoría no encontrada'), new OA\Response(response: 401, description: 'Sin sesión')])]
    public function destroy(Request $request, string $category, DeleteCategory $delete): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->respond(function () use ($user, $category, $delete): JsonResponse {
            $delete->execute($user, $category);

            return response()->json(null, 204);
        });
    }

    private function checkEditable(User $user, string $id): void
    {
        $category = Category::query()->visibleTo($user->id)->whereKey($id)->first()
            ?? throw new CategoryException('Categoría no encontrada.', 404);
        if ($category->isSystem()) {
            throw new CategoryException('Las categorías del sistema no se pueden modificar.', 403);
        }
    }

    /** @return array<string, mixed> */
    private function validate(Request $request, bool $updating): array
    {
        if (is_string($request->input('label'))) {
            $request->merge(['label' => trim($request->input('label'))]);
        }

        return $request->validate([
            'label' => [$updating ? 'sometimes' : 'required', 'required', 'string', 'min:1', 'max:50', 'not_regex:/\p{Cc}/u'],
            'kind' => [$updating ? 'sometimes' : 'required', 'required', Rule::in(Category::KINDS)],
        ], [
            'required' => 'El campo es obligatorio.', 'string' => 'La etiqueta debe ser texto.',
            'min' => 'La etiqueta no puede estar vacía.', 'max' => 'La etiqueta no puede superar 50 caracteres.',
            'not_regex' => 'La etiqueta no admite caracteres de control.', 'in' => 'El tipo no está admitido.',
        ]);
    }

    /** @return array{id: string, code: ?string, label: string, kind: string, is_system: bool} */
    private function payload(Category $category): array
    {
        return ['id' => $category->id, 'code' => $category->code, 'label' => $category->label, 'kind' => $category->kind, 'is_system' => $category->isSystem()];
    }

    /** @param Closure(): JsonResponse $operation */
    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation();
        } catch (CategoryException $exception) {
            return response()->json(['message' => $exception->getMessage(), ...($exception->errors === [] ? [] : ['errors' => $exception->errors])], $exception->status);
        }
    }
}
