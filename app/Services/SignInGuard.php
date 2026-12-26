<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class SignInGuard
{
    public function __construct(
        private readonly LoginCaptchaService $captcha,
    ) {}

    public function isWeb(Request $request): bool
    {
        return strtolower((string) $request->header('X-Client')) === 'web';
    }

    public function lockedResponse(string $key, int $maxAttempts, Request $request, string $subject): ?JsonResponse
    {
        if (! RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return null;
        }

        $seconds = RateLimiter::availableIn($key);
        $payload = [
            'success' => false,
            'message' => "Too many login attempts. Please try again in {$seconds} seconds.",
            'retry_after' => $seconds,
        ];

        return response()->json(
            $this->withCaptcha($payload, $request, $subject),
            429
        )->header('Retry-After', (string) $seconds);
    }

    /**
     * Website callers that already tripped the lock must solve the CAPTCHA
     * before the password is checked. Phone and direct clients are not asked.
     */
    public function captchaResponse(Request $request, string $subject, ?string $captchaId, ?string $captchaCode): ?JsonResponse
    {
        if (! $this->isWeb($request) || ! $this->captcha->required($subject)) {
            return null;
        }

        if ($this->captcha->check($captchaId, $captchaCode)) {
            return null;
        }

        return response()->json($this->withCaptcha([
            'success' => false,
            'message' => 'Enter the characters in the image before trying again.',
        ], $request, $subject), 428);
    }

    public function recordFailure(string $key, int $decaySeconds, int $maxAttempts, string $subject): void
    {
        RateLimiter::hit($key, $decaySeconds);
        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $this->captcha->markRequired($subject);
        }
    }

    public function clearLock(string $key, string $subject): void
    {
        RateLimiter::clear($key);
        $this->captcha->clear($subject);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function withCaptcha(array $payload, Request $request, string $subject): array
    {
        if (! $this->isWeb($request) || ! $this->captcha->required($subject)) {
            return $payload;
        }

        $payload['captcha_required'] = true;

        return array_merge($payload, $this->captcha->issue());
    }
}
