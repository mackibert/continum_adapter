<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class Jwt {
    public function __construct(private string $secret, private int $lifetime = 18000) {
        if (strlen($secret) < 64) throw new ApiError(503, ['error'=>'REST-JWT-Schlüssel fehlt oder ist zu kurz.']);
    }
    private static function encode(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
    private static function decode(string $value): string {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) throw new ApiError(401, ['error'=>'Ungültiges Token.']);
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) throw new ApiError(401, ['error'=>'Ungültiges Token.']);
        return $decoded;
    }
    public function issue(array $claims, ?int $now = null): string {
        $now ??= time();
        $claims = array_merge($claims, ['iss'=>'dhs-admin-rest', 'iat'=>$now, 'exp'=>$now+$this->lifetime, 'jti'=>bin2hex(random_bytes(24))]);
        $head = self::encode('{"alg":"HS512","typ":"JWT"}');
        $body = self::encode(json_encode($claims, JSON_THROW_ON_ERROR));
        return $head.'.'.$body.'.'.self::encode(hash_hmac('sha512', $head.'.'.$body, $this->secret, true));
    }
    public function verify(string $token, ?int $now = null): array {
        try {
            if (strlen($token)>8192) throw new \RuntimeException();
            $parts = explode('.', $token);
            if (count($parts)!==3) throw new \RuntimeException();
            [$head,$body,$sig] = $parts;
            $header = json_decode(self::decode($head), true, 16, JSON_THROW_ON_ERROR);
            if (($header['alg']??'')!=='HS512' || ($header['typ']??'')!=='JWT') throw new \RuntimeException();
            if (!hash_equals(hash_hmac('sha512', $head.'.'.$body, $this->secret, true), self::decode($sig))) throw new \RuntimeException();
            $claims = json_decode(self::decode($body), true, 32, JSON_THROW_ON_ERROR);
            $now ??= time();
            if (($claims['iss']??'')!=='dhs-admin-rest' || !is_int($claims['exp']??null) || $claims['exp']<=$now || !is_int($claims['iat']??null) || $claims['iat']>$now+30 || !is_string($claims['sub']??null) || !is_string($claims['jti']??null)) throw new \RuntimeException();
            return $claims;
        } catch (\Throwable) { throw new ApiError(401, ['error'=>'Ungültiges oder abgelaufenes Token.']); }
    }
}
