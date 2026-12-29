<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Throwable;

class ApiDocsController extends Controller
{
    public function ui(): View
    {
        return view('docs.api', [
            'title' => (string) config('scramble.ui.title', 'AxisOne Skip API'),
            'description' => (string) config('scramble.info.description', ''),
            'version' => (string) config('scramble.info.version', config('version.current', '1.0.0')),
            'specUrl' => route('api.docs.json', [], false),
        ]);
    }

    public function spec(): JsonResponse
    {
        $prefix = trim((string) config('scramble.api_path', 'api/v1'), '/');
        $prefixSlash = $prefix.'/';
        $paths = [];
        $tags = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            if ($uri !== $prefix && ! str_starts_with($uri, $prefixSlash)) {
                continue;
            }

            $relative = $uri === $prefix ? '/' : '/'.substr($uri, strlen($prefixSlash));
            $tag = $this->resolveTag($relative);
            $tags[$tag] = true;

            $parameters = $this->extractPathParameters($relative);
            $requiresAuth = $this->requiresSanctumAuth($route);
            $summary = $this->resolveSummary($route);

            foreach ($route->methods() as $method) {
                $httpMethod = strtolower($method);
                if (in_array($httpMethod, ['head', 'options'], true)) {
                    continue;
                }

                $operation = [
                    'tags' => [$tag],
                    'summary' => $summary !== '' ? $summary : strtoupper($httpMethod).' '.$relative,
                    'responses' => [
                        '200' => ['description' => '请求成功'],
                    ],
                ];

                if ($route->getName()) {
                    $operation['operationId'] = $httpMethod.'.'.$route->getName();
                }

                if ($parameters !== []) {
                    $operation['parameters'] = $parameters;
                }

                if ($requiresAuth) {
                    $operation['security'] = [['bearerAuth' => []]];
                    $operation['responses']['401'] = ['description' => '未认证'];
                    $operation['responses']['403'] = ['description' => '无访问权限'];
                }

                if (in_array($httpMethod, ['post', 'put', 'patch'], true)) {
                    $operation['responses']['422'] = ['description' => '参数校验失败'];
                }

                $paths[$relative][$httpMethod] = $operation;
            }
        }

        ksort($paths);
        $tagNames = array_keys($tags);
        sort($tagNames);

        return response()->json([
            'openapi' => '3.1.0',
            'info' => [
                'title' => (string) config('scramble.ui.title', 'AxisOne Skip API'),
                'version' => (string) config('scramble.info.version', config('version.current', '1.0.0')),
                'description' => (string) config('scramble.info.description', ''),
            ],
            'servers' => [
                ['url' => url($prefix)],
            ],
            'tags' => array_map(static fn (string $name): array => ['name' => $name], $tagNames),
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'Sanctum',
                    ],
                ],
            ],
        ], 200, ['Cache-Control' => 'private, max-age=60']);
    }

    private function resolveTag(string $relativePath): string
    {
        $segments = array_values(array_filter(explode('/', trim($relativePath, '/'))));

        return $segments[0] ?? 'general';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractPathParameters(string $relativePath): array
    {
        if (! preg_match_all('/\{([a-zA-Z0-9_]+)(\?)?\}/', $relativePath, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $parameters = [];
        foreach ($matches as $match) {
            $parameters[] = [
                'name' => $match[1],
                'in' => 'path',
                'required' => ($match[2] ?? '') !== '?',
                'schema' => ['type' => 'string'],
            ];
        }

        return $parameters;
    }

    private function requiresSanctumAuth(LaravelRoute $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'auth:')) {
                return true;
            }
        }

        return false;
    }

    private function resolveSummary(LaravelRoute $route): string
    {
        $action = $route->getActionName();
        if (! is_string($action) || $action === 'Closure') {
            return '';
        }

        try {
            if (str_contains($action, '@')) {
                [$class, $method] = explode('@', $action, 2);
            } else {
                $class = $action;
                $method = '__invoke';
            }

            if (! class_exists($class) || ! method_exists($class, $method)) {
                return '';
            }

            $doc = (new ReflectionMethod($class, $method))->getDocComment();
            if (! is_string($doc) || $doc === '') {
                return '';
            }

            foreach (preg_split('/\R/', $doc) ?: [] as $line) {
                $clean = trim(preg_replace('/^\s*\/?\*+\/?\s*/', '', $line) ?? '');
                if ($clean === '' || str_starts_with($clean, '@')) {
                    continue;
                }

                return $clean;
            }
        } catch (Throwable) {
            return '';
        }

        return '';
    }
}
