<?php

namespace App\Http\Controllers;

use App\Services\Security\PowCaptchaService;
use Illuminate\Http\JsonResponse;

class CaptchaChallengeController extends Controller
{
    public function __invoke(PowCaptchaService $service): JsonResponse
    {
        return response()
            ->json($service->createChallenge())
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }
}
