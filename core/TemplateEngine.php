<?php
declare(strict_types=1);

/**
 * TemplateEngine — lädt HTML-Mail-Templates und ersetzt {{PLATZHALTER}}.
 *
 * Sucht Templates in mehreren bekannten Verzeichnissen, damit die bestehenden
 * Template-Dateien (mailer_v2, frb_helper, mailservice/templates,
 * reporter/mail_templates …) ohne Verschieben weiter nutzbar sind. Neue
 * Templates gehören nach core/templates/.
 *
 * Dateinamens-Konventionen (in dieser Reihenfolge geprüft):
 *   <dir>/template_<name>.html
 *   <dir>/mail_template_<name>.html
 *   <dir>/<name>.html
 *
 * Platzhalter: {{KEY}} — nur [A-Z0-9_] (verhindert Injection/kaputte Keys).
 */
final class TemplateEngine
{
    /** @var string[] */
    private array $dirs;

    public function __construct(?array $dirs = null)
    {
        $this->dirs = $dirs ?? [
            __DIR__ . '/templates',
            '/data/app/vhosts/adapter/mailer_v2',
            '/data/app/vhosts/adapter/frb_helper',
            '/data/app/vhosts/adapter/mailservice/templates',
            '/data/app/vhosts/adapter/reporter/mail_templates',
            '/data/app/vhosts/adapter/reporter_stage/mail_templates',
        ];
    }

    public function exists(string $name): bool
    {
        return $this->resolve($name) !== null;
    }

    /**
     * @param array<string,scalar> $placeholders
     */
    public function render(string $name, array $placeholders = []): string
    {
        $path = $this->resolve($name);
        if ($path === null) {
            throw new \RuntimeException("Template nicht gefunden: {$name}");
        }
        $html = (string) file_get_contents($path);

        foreach ($placeholders as $key => $value) {
            $key = strtoupper((string) $key);
            if (!preg_match('/^[A-Z0-9_]+$/', $key)) {
                continue;
            }
            $html = str_replace('{{' . $key . '}}', (string) $value, $html);
        }
        return $html;
    }

    private function resolve(string $name): ?string
    {
        // basename() verhindert Path-Traversal
        $name = basename($name);
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            return null;
        }
        foreach ($this->dirs as $dir) {
            foreach (["template_{$name}.html", "mail_template_{$name}.html", "{$name}.html"] as $file) {
                $candidate = rtrim($dir, '/') . '/' . $file;
                if (is_file($candidate) && is_readable($candidate)) {
                    return $candidate;
                }
            }
        }
        return null;
    }
}
