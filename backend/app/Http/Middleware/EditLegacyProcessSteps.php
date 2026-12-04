<?php

namespace App\Http\Middleware;

use App\Services\Execution\NativeProcessRouting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EditLegacyProcessSteps
{
    public function handle(Request $request, Closure $next): Response
    {
        $template = $request->route('process_template') ?? $request->route('template_step')?->processTemplate;
        $product = $request->route('product_type') ?? $template?->productType;
        abort_unless($template && $product, 404);
        NativeProcessRouting::authorizeOwner($request->user(), $product, $template);

        return NativeProcessRouting::editLegacySteps($template, $request->user(), fn () => $next($request));
    }
}
