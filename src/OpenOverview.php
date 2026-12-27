<?php

namespace MinecraftManager;

use App\Filament\App\Resources\Servers\Pages\ListServers;
use Closure;
use Illuminate\Http\Request;
use MinecraftManager\Filament\Server\Pages\Overview;
use Symfony\Component\HttpFoundation\Response;

/** The panel links its server list to the console. For Minecraft servers that click opens the overview, every other way to the console stays. */
final class OpenOverview
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = fn (string $url) => rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        if ($request->isMethod('GET') && $request->routeIs('filament.server.pages.console') && $request->headers->has('referer')
            && $path((string) $request->headers->get('referer')) === $path(ListServers::getUrl(panel: 'app')) && Overview::canAccess()) {
            return redirect(Overview::getUrl());
        }

        return $next($request);
    }
}
