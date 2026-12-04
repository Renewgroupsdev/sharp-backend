<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Support\MobileApiCatalog;
use App\Support\MobileRoleId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Throwable;

/**
 * Public tools to try the mobile API:
 *   GET /api/mobile/collection         Postman collection (v2.1), built from the registered routes
 *   GET /api/mobile/collection/routes  the same list as plain JSON
 *   GET /api/mobile/tester             a browser page to sign in and call every endpoint
 */
class CollectionController extends MobileAppController
{
    public function postman(): JsonResponse|Response
    {
        return $this->read(function () {
            $folders = [];
            foreach (MobileApiCatalog::endpoints() as $e) {
                $folders[$e['folder']][] = $this->postmanItem($e);
            }
            ksort($folders);

            $collection = [
                'info' => [
                    'name' => 'Sharp Mobile API',
                    'description' => 'Mobile app API (/api/mobile). Run "POST /auth/login" first: it stores {{token}}, {{role_id}} and {{role}} for every other request. Role ids: '
                        .collect(MobileRoleId::all())->map(fn ($r) => "{$r['id']}={$r['key']}")->implode(', ').'.',
                    'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
                ],
                'auth' => ['type' => 'bearer', 'bearer' => [['key' => 'token', 'value' => '{{token}}', 'type' => 'string']]],
                'variable' => [
                    ['key' => 'baseUrl', 'value' => url('/api/mobile')],
                    ['key' => 'token', 'value' => ''],
                    ['key' => 'role_id', 'value' => '1'],
                    ['key' => 'role', 'value' => 'super_admin'],
                ],
                'item' => collect($folders)->map(fn (array $items, string $name) => ['name' => $name, 'item' => $items])->values()->all(),
            ];

            return response()->json($collection, 200, [
                'Content-Disposition' => 'inline; filename="sharp-mobile-api.postman_collection.json"',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        });
    }

    public function routes(): JsonResponse
    {
        return $this->read(fn () => $this->success([
            'base_url' => url('/api/mobile'),
            'roles' => MobileRoleId::all(),
            'endpoints' => MobileApiCatalog::endpoints(),
        ]));
    }

    public function tester(): Response
    {
        try {
            return response(file_get_contents(resource_path('mobile/tester.html')), 200, ['Content-Type' => 'text/html; charset=utf-8']);
        } catch (Throwable $e) {
            return response('Tester page is missing.', 500);
        }
    }

    /** @param  array<string, mixed>  $e */
    private function postmanItem(array $e): array
    {
        $path = preg_replace('/\{(\w+)\}/', ':$1', $e['path']);
        $path = str_replace(':role_id', '{{role_id}}', $path);
        $segments = explode('/', $path);
        $query = collect($e['query'])->map(fn ($v, $k) => ['key' => $k, 'value' => (string) $v, 'disabled' => $v === '' || $v === 'all'])->values()->all();
        $headers = [['key' => 'Accept', 'value' => 'application/json']];
        if (str_contains($e['path'], '{role_id}')) {
            $headers[] = ['key' => 'X-Role-Id', 'value' => '{{role_id}}'];
            $headers[] = ['key' => 'X-Role', 'value' => '{{role}}'];
        }

        $request = [
            'method' => $e['method'],
            'header' => $headers,
            'url' => [
                'raw' => '{{baseUrl}}/'.$path.($query ? '?'.collect($query)->map(fn ($q) => $q['key'].'='.$q['value'])->implode('&') : ''),
                'host' => ['{{baseUrl}}'],
                'path' => $segments,
                'query' => $query,
                'variable' => collect($e['params'])->reject(fn ($v, $k) => $k === 'role_id')->map(fn ($v, $k) => ['key' => $k, 'value' => $v])->values()->all(),
            ],
        ];
        if ($e['body'] !== null) {
            $request['header'][] = ['key' => 'Content-Type', 'value' => 'application/json'];
            $request['body'] = ['mode' => 'raw', 'raw' => json_encode($e['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'options' => ['raw' => ['language' => 'json']]];
        } elseif ($e['multipart'] !== null) {
            $request['body'] = ['mode' => 'formdata', 'formdata' => collect($e['multipart'])->map(
                fn ($v, $k) => $v === '@file' ? ['key' => $k, 'type' => 'file', 'src' => []] : ['key' => $k, 'type' => 'text', 'value' => (string) $v],
            )->values()->all()];
        }
        if (! $e['auth']) {
            $request['auth'] = ['type' => 'noauth'];
        }

        $item = ['name' => $e['name'], 'request' => $request];
        if ($e['path'] === 'auth/login') {
            $item['event'] = [[
                'listen' => 'test',
                'script' => ['type' => 'text/javascript', 'exec' => [
                    'const j = pm.response.json();',
                    'if (j.success) {',
                    "  pm.collectionVariables.set('token', j.data.token);",
                    "  pm.collectionVariables.set('role_id', j.data.user.role_id);",
                    "  pm.collectionVariables.set('role', j.data.user.role);",
                    '}',
                ]],
            ]];
        }

        return $item;
    }
}
