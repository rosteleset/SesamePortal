<?php

declare(strict_types=1);

namespace SesamePortal;

final class IsdnCall
{
    public static function phone(string $input): ?string
    {
        $number = preg_replace('/[\s().-]/', '', $input);
        if (preg_match('/^8(\d{10})$/D', $number, $m)) $number = '7' . $m[1];
        return preg_match('/^\+?([1-9]\d{6,14})$/D', $number, $m) ? '+' . $m[1] : null;
    }

    // Match RBT caller-ID variants. Only an explicit positive response confirms a call.
    public static function confirmed(array $settings, string $phone): ?bool
    {
        if (!$settings['enabled'] || $settings['token'] === '' || self::phone($phone) !== $phone) return null;
        $numbers = [$phone];
        if (preg_match('/^\+7(\d{10})$/D', $phone, $m)) {
            $numbers[] = '7' . $m[1];
            $numbers[] = '8' . $m[1];
        }
        $deadline = microtime(true) + 5;
        foreach ($numbers as $number) {
            $timeout = (int)(($deadline - microtime(true)) * 1000);
            if ($timeout <= 0) return null;
            $url = $settings['endpoint'] . '?' . http_build_query([
                'action' => 'checkIncoming', 'mobile' => $number, 'secret' => $settings['token'],
            ], '', '&', PHP_QUERY_RFC3986);
            $ch = curl_init($url);
            $body = '';
            curl_setopt_array($ch, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT_MS => $timeout, CURLOPT_CONNECTTIMEOUT_MS => min(2000, $timeout),
                CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$body): int {
                    if (strlen($body) + strlen($data) > 128) return 0;
                    $body .= $data;
                    return strlen($data);
                },
            ]);
            if (curl_exec($ch) !== true || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) return null;
            $result = filter_var(trim($body), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($result !== false) return $result;
        }
        return false;
    }
}
