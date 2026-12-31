<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApiAdmin;
use App\Support\Pfa\AdminApiAccess;
use App\Support\Pfa\ApiResources;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use OutOfBoundsException;

final class ApiResourceController
{
    public function __invoke(Request $request, ApiResources $resources): JsonResponse
    {
        /** @var ApiAdmin $admin */
        $admin = $request->user();
        /** @var string $resource */
        $resource = $request->route('resource');
        /** @var string|null $id */
        $id = $request->route('id');
        $operation = match ($request->method()) {
            'HEAD','GET' => 'read',
            'POST' => 'create',
            'PATCH','PUT' => 'update',
            'DELETE' => 'delete',
            default => abort(405),
        };
        $input = [];
        if ($operation === 'create' || $operation === 'update') {
            abort_unless($request->isJson(), 415);
            $payload = json_decode($request->getContent());
            if (! is_object($payload)) {
                return response()->json(['message' => 'Expected a JSON object.'], 400);
            }
            $input = get_object_vars($payload);
        }
        if ($resource === 'mailboxes' && $operation === 'read' && $request->query->has('preview')) {
            $input = ['preview' => $request->query('preview')];
        }
        if ($resource === 'mailboxes' && $operation === 'delete') {
            if (! in_array(trim($request->getContent()), ['', '[]', '{}'], true)) {
                return response()->json(['message' => 'Use query parameters for mailbox deletion.'], 422);
            }
            $input = $request->query();
        }
        $limit = filter_var($request->query('limit', '25'), FILTER_VALIDATE_INT);
        $offset = filter_var($request->query('offset', '0'), FILTER_VALIDATE_INT);
        if ($limit === false || $offset === false) {
            return response()->json(['message' => 'Invalid pagination.'], 422);
        }
        try {
            $result = $resources->execute(new AdminApiAccess($admin), $resource, $operation, $id, $input,
                $limit, $offset);
        } catch (AuthorizationException) {
            return response()->json(['message' => 'Forbidden.'], 403);
        } catch (OutOfBoundsException) {
            return response()->json(['message' => 'Not found.'], 404);
        } catch (InvalidArgumentException) {
            return response()->json(['message' => 'Invalid input or operation.'], 422);
        }

        return response()->json(['data' => $result], $operation === 'create' ? 201 : 200, ['Cache-Control' => 'private, no-store']);
    }
}
