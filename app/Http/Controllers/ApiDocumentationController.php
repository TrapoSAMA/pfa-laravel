<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Composer\InstalledVersions;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ApiDocumentationController
{
    public function specification(): BinaryFileResponse
    {
        return response()->file(base_path('DOCUMENTS/openapi.json'), ['Content-Type' => 'application/json']);
    }

    public function asset(string $file): BinaryFileResponse
    {
        $type = match ($file) {
            'swagger-ui.css' => 'text/css',
            'swagger-ui-bundle.js' => 'application/javascript',
            default => abort(404),
        };

        return response()->file(InstalledVersions::getInstallPath('swagger-api/swagger-ui').'/dist/'.$file, [
            'Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
