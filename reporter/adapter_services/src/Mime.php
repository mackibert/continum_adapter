<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class Mime {
    public static function body(string $raw, string $fallback = '', int $depth = 0): string {
        if ($raw==='') return $fallback;
        if ($depth>10) return $fallback;
        if (!preg_match('/^[A-Za-z][A-Za-z0-9-]*:\s/',$raw)) return $raw;
        $parts=preg_split('/\r?\n\r?\n/',$raw,2);
        if (count($parts)<2) return $fallback;
        [$headers,$body]=$parts;
        $headers=preg_replace('/\r?\n[ \t]+/',' ',$headers);
        if (preg_match('/^Content-Disposition:\s*attachment/im',$headers)) return '';
        if (preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i',$headers,$m)) {
            $boundary=$m[1]!==''?$m[1]:$m[2]; $text='';
            foreach (explode('--'.$boundary,$body) as $part) {
                $part=ltrim($part,"\r\n");
                if (!preg_match('/^Content-Type:/im',$part)) continue;
                $value=self::body($part,'',$depth+1);
                if (preg_match('/^Content-Type:\s*(text\/html|multipart\/)/im',$part) && $value!=='') return $value;
                if ($text==='') $text=$value;
            }
            return $text!==''?$text:$fallback;
        }
        if (preg_match('/^Content-Transfer-Encoding:\s*base64/im',$headers)) $body=base64_decode($body,true)?:'';
        elseif (preg_match('/^Content-Transfer-Encoding:\s*quoted-printable/im',$headers)) $body=quoted_printable_decode($body);
        if (preg_match('/charset\s*=\s*"?([^";\s]+)/i',$headers,$m)) {
            try { $body=mb_convert_encoding($body,'UTF-8',$m[1]); } catch (\ValueError) { return $fallback; }
        }
        return trim($body);
    }
}
