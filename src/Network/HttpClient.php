<?php
declare(strict_types=1);

namespace Reals\Network;

/**
 * Tenká obálka nad wp_remote_request: JSON odpověď, sjednocené chyby (Graph API i TikTok).
 * Podporuje form-urlencoded, JSON body i binární upload.
 */
class HttpClient
{
    /**
     * @param array<string,scalar|array>  $query
     * @param array<string,scalar>|null   $form     application/x-www-form-urlencoded
     * @param array<string,mixed>|null    $json     application/json (má přednost před $form)
     * @param string|null                 $binary   surová tělo (např. video bytes)
     * @param array<string,string>        $headers
     * @return array<string,mixed>
     * @throws ApiException
     */
    public function request(
        string $method,
        string $url,
        array $query = [],
        ?array $form = null,
        array $headers = [],
        ?array $json = null,
        ?string $binary = null,
        int $timeout = 30
    ): array {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $args = [
            'method'      => strtoupper($method),
            'timeout'     => $timeout,
            'redirection' => 0,
            'sslverify'   => true,
            'user-agent'  => 'RealsSocial/' . (defined('REALS_VERSION') ? REALS_VERSION : '0.4.0'),
            'headers'     => $headers + ['Accept' => 'application/json'],
        ];

        if ($binary !== null) {
            $args['body'] = $binary;
            // Content-Type necháme na volajícím (např. video/mp4)
        } elseif ($json !== null) {
            $args['body'] = wp_json_encode($json) ?: '{}';
            $args['headers']['Content-Type'] = 'application/json';
        } elseif ($form !== null) {
            $args['body'] = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
            $args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
        }

        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            throw new ApiException($res->get_error_message(), 0, (string) $res->get_error_code(), true);
        }

        $http = (int) wp_remote_retrieve_response_code($res);
        $raw  = (string) wp_remote_retrieve_body($res);
        $body = json_decode($raw, true);
        $transient = $http === 429 || $http >= 500;

        if (!is_array($body)) {
            // LinkedIn finalizeUpload / některé REST akce vrací 200/201/204 s prázdným tělem = úspěch.
            if ($http >= 200 && $http < 300 && (trim($raw) === '' || strtolower(trim($raw)) === 'null')) {
                return ['_http' => $http, '_empty' => true];
            }
            if ($http >= 400) {
                $snippet = function_exists('mb_substr') ? mb_substr($raw, 0, 300) : substr($raw, 0, 300);
                throw new ApiException(
                    'Neočekávaná odpověď API (HTTP ' . $http . ').' . ($snippet !== '' ? ' ' . $snippet : ''),
                    $http,
                    '',
                    $transient
                );
            }
            if (trim($raw) === '') {
                throw new ApiException('Neočekávaná odpověď API (HTTP ' . $http . ').', $http, '', $transient);
            }
            return ['_raw' => $raw, '_http' => $http];
        }

        // Graph API: {"error":{"message","type","code","error_subcode","fbtrace_id"}}
        // TikTok:    {"error":{"code":"ok"|"...","message","log_id"}}
        if (isset($body['error'])) {
            $err = $body['error'];
            if (is_array($err)) {
                $code = (string) ($err['code'] ?? '');
                if ($code !== 'ok' && $code !== '0') {
                    $msg = (string) ($err['message'] ?? 'Chyba API');
                    $sub = isset($err['error_subcode']) ? (string) $err['error_subcode'] : '';
                    $trace = (string) ($err['fbtrace_id'] ?? $err['log_id'] ?? '');
                    // TikTok: přehlednější texty pro časté chyby
                    if ($code === 'unaudited_client_can_only_post_to_private_accounts'
                        || str_contains($msg, 'integration guidelines')
                    ) {
                        $msg = 'TikTok: neauditovaná/sandbox aplikace smí publikovat jen na soukromý účet '
                            . '(TikTok app: Nastavení → Soukromí → Soukromý účet) a pouze SELF_ONLY.';
                    } elseif ($code === 'url_ownership_unverified') {
                        $msg = 'TikTok: doména webu není ověřená pro PULL_FROM_URL (TikTok Developers → URL properties).';
                    } elseif ($code === 'picture_size_check_failed' || str_contains($msg, 'picture_size_check_failed')) {
                        $msg = 'TikTok: neplatné rozměry obrázku (min. 360×360 px, max. 1080p, JPEG/WebP, max. 20 MB).';
                    } elseif ($code === 'file_format_check_failed') {
                        $msg = 'TikTok: nepodporovaný formát (povolené JPEG a WebP).';
                    } elseif ($code === 'privacy_level_option_mismatch') {
                        $msg = 'TikTok: privacy_level neodpovídá creator_info – zkuste SELF_ONLY.';
                    }
                    if ($sub !== '') {
                        $msg .= " [subcode=$sub]";
                    }
                    if ($trace !== '') {
                        $msg .= " [trace=$trace]";
                    }
                    if ($code !== '' && $code !== 'ok') {
                        $msg .= " [code=$code]";
                    }
                    // Meta rate-limit codes
                    $metaTransient = in_array($code, ['4', '17', '32', '613', '80001', '80002'], true);
                    throw new ApiException($msg, $http, $code, $transient || $metaTransient);
                }
            } elseif (is_string($err) && $err !== '') {
                throw new ApiException((string) ($body['error_description'] ?? $err), $http, $err, $transient);
            }
        } elseif ($http >= 400) {
            throw new ApiException('Chyba API (HTTP ' . $http . ').', $http, '', $transient);
        }

        return $body;
    }

    /**
     * Zkratka pro JSON POST.
     * @param array<string,mixed> $json
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    public function postJson(string $url, array $json, array $headers = [], int $timeout = 30): array
    {
        return $this->request('POST', $url, [], null, $headers, $json, null, $timeout);
    }

    /**
     * Zkratka pro form POST.
     * @param array<string,scalar> $form
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    public function postForm(string $url, array $form, array $headers = [], int $timeout = 30): array
    {
        return $this->request('POST', $url, [], $form, $headers, null, null, $timeout);
    }

    /**
     * Multipart POST (upload souboru). Vyžaduje curl extension.
     * @param array<string,scalar> $fields
     * @param array<string,string> $files  field => absolute path
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    public function postMultipart(string $url, array $fields, array $files, array $headers = [], int $timeout = 300): array
    {
        if (!function_exists('curl_init')) {
            throw new ApiException('Pro upload souboru je potřeba PHP curl.', 0, 'curl_missing', false);
        }
        $post = [];
        foreach ($fields as $k => $v) {
            $post[$k] = (string) $v;
        }
        foreach ($files as $field => $path) {
            if (!is_readable($path)) {
                throw new ApiException('Soubor pro upload není čitelný: ' . $field, 0, 'file_unreadable', false);
            }
            $post[$field] = new \CURLFile($path, mime_content_type($path) ?: 'application/octet-stream', basename($path));
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ApiException('curl_init selhal.', 0, 'curl_init', true);
        }
        $hdr = [];
        foreach ($headers as $k => $v) {
            $hdr[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $hdr,
            CURLOPT_USERAGENT      => 'RealsSocial/' . (defined('REALS_VERSION') ? REALS_VERSION : '1.2.0'),
        ]);
        $raw  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new ApiException($err !== '' ? $err : 'curl_exec failed', 0, 'curl_error', true);
        }
        $body = json_decode((string) $raw, true);
        if ($http >= 400) {
            $msg = is_array($body) ? (string) ($body['error']['message'] ?? $body['message'] ?? $raw) : (string) $raw;
            throw new ApiException($msg !== '' ? $msg : ('HTTP ' . $http), $http, '', $http >= 500 || $http === 429);
        }
        return is_array($body) ? $body : ['raw' => $raw];
    }

    /**
     * Binární PUT (LinkedIn image/video upload). Vrací body + vybrané response headers (ETag).
     * @param array<string,string> $headers
     * @return array{body:array<string,mixed>, headers:array<string,string>, etag:?string}
     * @throws ApiException
     */
    public function putBinary(string $url, string $binary, array $headers = [], int $timeout = 120): array
    {
        $args = [
            'method'      => 'PUT',
            'timeout'     => $timeout,
            'redirection' => 0,
            'sslverify'   => true,
            'user-agent'  => 'RealsSocial/' . (defined('REALS_VERSION') ? REALS_VERSION : '1.2.0'),
            'headers'     => $headers,
            'body'        => $binary,
        ];
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            throw new ApiException($res->get_error_message(), 0, (string) $res->get_error_code(), true);
        }
        $http = (int) wp_remote_retrieve_response_code($res);
        $raw  = (string) wp_remote_retrieve_body($res);
        $hdrs = wp_remote_retrieve_headers($res);
        $flat = [];
        if (is_object($hdrs) && method_exists($hdrs, 'getAll')) {
            foreach ($hdrs->getAll() as $k => $v) {
                $flat[strtolower((string) $k)] = is_array($v) ? (string) end($v) : (string) $v;
            }
        } elseif (is_array($hdrs)) {
            foreach ($hdrs as $k => $v) {
                $flat[strtolower((string) $k)] = is_array($v) ? (string) end($v) : (string) $v;
            }
        }
        $etag = $flat['etag'] ?? null;
        if (is_string($etag)) {
            $etag = trim($etag, "\" \t");
        } else {
            $etag = null;
        }
        if ($http >= 400) {
            $body = json_decode($raw, true);
            $msg = is_array($body) ? (string) ($body['message'] ?? $body['error'] ?? $raw) : $raw;
            throw new ApiException($msg !== '' ? $msg : ('HTTP ' . $http), $http, '', $http >= 500);
        }
        $body = json_decode($raw, true);
        return [
            'body'    => is_array($body) ? $body : [],
            'headers' => $flat,
            'etag'    => $etag,
        ];
    }
}
