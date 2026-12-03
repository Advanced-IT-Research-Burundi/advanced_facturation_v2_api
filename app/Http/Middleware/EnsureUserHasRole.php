<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restreint une route à certains rôles, par nom ou par libellé : role:admin,super_admin
 */
class EnsureUserHasRole
{
    /**
     * Libellés français acceptés pour chaque nom de rôle.
     *
     * @var array<string, string>
     */
    private const ROLE_LABELS = [
        'admin' => 'administrateur',
        'super_admin' => 'super administrateur',
    ];

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $allowed = collect($roles)->map(fn ($role) => strtolower($role));

        $hasRole = $request->user()?->roles->contains(function ($role) use ($allowed) {
            $name = strtolower($role->name ?? '');
            $label = strtolower($role->label ?? '');

            return $allowed->contains($name)
                || $allowed->contains(fn ($allowedRole) => (self::ROLE_LABELS[$allowedRole] ?? null) === $label);
        });

        if (! $hasRole) {
            return response()->json([
                'success' => false,
                'message' => 'Accès refusé pour votre rôle.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
