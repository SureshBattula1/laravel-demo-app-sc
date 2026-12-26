<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class LoginCaptchaService
{
    public function required(string $subject): bool
    {
        return Cache::has($this->requiredKey($subject));
    }

    public function markRequired(string $subject): void
    {
        Cache::put($this->requiredKey($subject), true, now()->addMinutes(30));
    }

    public function clear(string $subject): void
    {
        Cache::forget($this->requiredKey($subject));
    }

    /**
     * @return array{captcha_id: string, captcha_image: string}
     */
    public function issue(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        $length = strlen($alphabet) - 1;
        for ($i = 0; $i < 5; $i++) {
            $code .= $alphabet[random_int(0, $length)];
        }

        $id = Str::random(40);
        Cache::put(
            $this->answerKey($id),
            hash_hmac('sha256', $code, $this->secret()),
            now()->addMinutes(10)
        );

        return [
            'captcha_id' => $id,
            'captcha_image' => $this->svg($code),
        ];
    }

    public function check(?string $id, ?string $code): bool
    {
        if ($id === null || $code === null || $id === '' || $code === '') {
            return false;
        }

        $stored = Cache::pull($this->answerKey($id));
        if (! is_string($stored)) {
            return false;
        }

        $normalized = strtoupper(preg_replace('/\s+/', '', $code) ?? '');

        return hash_equals($stored, hash_hmac('sha256', $normalized, $this->secret()));
    }

    private function svg(string $code): string
    {
        $letters = '';
        $x = 18;
        foreach (str_split($code) as $letter) {
            $y = random_int(28, 40);
            $rotate = random_int(-18, 18);
            $letters .= '<text x="'.$x.'" y="'.$y.'" transform="rotate('.$rotate.' '.$x.' '.$y.')" '
                .'font-family="monospace" font-size="28" fill="#123">'.htmlspecialchars($letter, ENT_QUOTES).'</text>';
            $x += 28;
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="180" height="56" viewBox="0 0 180 56">'
            .'<rect width="180" height="56" fill="#f4f7fb"/>'
            .'<line x1="0" y1="'.random_int(10, 46).'" x2="180" y2="'.random_int(10, 46).'" stroke="#88a" stroke-width="2"/>'
            .'<line x1="0" y1="'.random_int(10, 46).'" x2="180" y2="'.random_int(10, 46).'" stroke="#aac" stroke-width="1"/>'
            .$letters
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    private function secret(): string
    {
        $key = (string) config('services.captcha.secret');
        if ($key === '') {
            $key = (string) config('app.key');
        }

        if ($key === '') {
            throw new \RuntimeException('CAPTCHA_SECRET is not configured.');
        }

        return $key;
    }

    private function requiredKey(string $subject): string
    {
        return 'login-captcha:'.hash('sha256', $subject);
    }

    private function answerKey(string $id): string
    {
        return 'login-captcha-answer:'.$id;
    }
}
