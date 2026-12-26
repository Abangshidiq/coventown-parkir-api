<?php

namespace App\Http\Middleware;

use App\Events\ParkingChanged;
use App\Services\SlotAssigner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AssignPendingSlots
{
    public function __construct(private SlotAssigner $assigner)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->assigner->syncSafely() > 0) {
            ParkingChanged::notify();
        }

        return $next($request);
    }
}