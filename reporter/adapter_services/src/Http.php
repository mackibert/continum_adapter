<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class ApiError extends \RuntimeException {
    public function __construct(public int $status, public mixed $payload) { parent::__construct('REST request failed'); }
}
final class Request {
    public function __construct(public string $method, public string $path, public array $headers = [], public string $body = '', public array $query = [], public string $ip = '', public array $files = []) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }
    public function header(string $name): string { return (string)($this->headers[strtolower($name)] ?? ''); }
    public function json(): array {
        try { $value = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new ApiError(400, ['error'=>'Ungültiges JSON.']); }
        if (!is_array($value) || !str_starts_with(ltrim($this->body), '{')) throw new ApiError(400, ['error'=>'JSON-Objekt erforderlich.']);
        return $value;
    }
    public static function text(array $data, string $key, int $max = 255): string {
        if (!isset($data[$key]) || !is_string($data[$key]) || strlen($data[$key]) > $max || $data[$key] === '') throw new ApiError(400, ['error'=>'Ungültiges Feld: '.$key]);
        return $data[$key];
    }
}
final class Response {
    // Internal telemetry only; never serialized into API responses.
    public ?string $monitorOutcome = null;
    public function __construct(public int $status = 200, public mixed $body = null, public array $headers = []) {}
    public function send(): never {
        http_response_code($this->status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($this->headers as $key=>$value) header($key.': '.$value);
        if ($this->body !== null) echo json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        exit;
    }
}
