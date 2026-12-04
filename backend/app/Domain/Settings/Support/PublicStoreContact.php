<?php

declare(strict_types=1);

namespace App\Domain\Settings\Support;

/**
 * Filtra dados institucionais antes de chegarem ao cliente (vitrine, e-mails).
 *
 * Placeholders de exemplo (CNPJ zerado, "a definir", e-mail .local, telefone
 * fictício) geram desconfiança na compra: em vez de exibi-los, devolvemos
 * string vazia para que a interface simplesmente oculte o campo.
 */
final class PublicStoreContact
{
    /** Domínio digitado errado no backoffice (sem MX) → domínio oficial. */
    private const EMAIL_DOMAIN_FIXES = [
        'misturafemina.com.br' => 'misturafeminina.com.br',
    ];

    private const PLACEHOLDER_MARKERS = [
        'a definir',
        'definir no backoffice',
        'exemplo',
        'placeholder',
        'lorem ipsum',
    ];

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function sanitize(array $config): array
    {
        $config['cnpj'] = self::cnpj($config['cnpj'] ?? null);
        $config['address'] = self::text($config['address'] ?? null);
        $config['company_legal_name'] = self::text($config['company_legal_name'] ?? null);
        $config['email'] = self::email($config['email'] ?? null);
        $config['phone'] = self::phone($config['phone'] ?? null);
        $config['whatsapp_number'] = self::whatsapp($config['whatsapp_number'] ?? null);

        return $config;
    }

    /** CNPJ formatado (00.000.000/0000-00) somente se os dígitos verificadores forem válidos. */
    public static function cnpj(mixed $value): string
    {
        $digits = preg_replace('/\D/', '', (string) $value) ?? '';
        if (! self::isValidCnpj($digits)) {
            return '';
        }

        return sprintf(
            '%s.%s.%s/%s-%s',
            substr($digits, 0, 2),
            substr($digits, 2, 3),
            substr($digits, 5, 3),
            substr($digits, 8, 4),
            substr($digits, 12, 2),
        );
    }

    public static function isValidCnpj(string $digits): bool
    {
        if (strlen($digits) !== 14 || preg_match('/^(\d)\1{13}$/', $digits) === 1) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length - 7;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $digits[$i] * $weight;
                $weight = $weight === 2 ? 9 : $weight - 1;
            }
            $check = $sum % 11 < 2 ? 0 : 11 - ($sum % 11);
            if ((int) $digits[$length] !== $check) {
                return false;
            }
        }

        return true;
    }

    public static function text(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }
        $lower = mb_strtolower($text);
        foreach (self::PLACEHOLDER_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return '';
            }
        }

        return $text;
    }

    public static function email(mixed $value): string
    {
        $email = mb_strtolower(trim((string) $value));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);
        $domain = self::EMAIL_DOMAIN_FIXES[$domain] ?? $domain;
        if (preg_match('/\.(local|localhost|test|example|invalid)$/', $domain) === 1
            || in_array($domain, ['example.com', 'example.org', 'example.net'], true)) {
            return '';
        }

        return $local.'@'.$domain;
    }

    /** Telefone brasileiro formatado; vazio para números fictícios. */
    public static function phone(mixed $value): string
    {
        $digits = self::nationalDigits($value);
        if ($digits === null) {
            return '';
        }
        $ddd = substr($digits, 0, 2);
        $number = substr($digits, 2);

        return strlen($number) === 9
            ? sprintf('(%s) %s-%s', $ddd, substr($number, 0, 5), substr($number, 5))
            : sprintf('(%s) %s-%s', $ddd, substr($number, 0, 4), substr($number, 4));
    }

    /** WhatsApp somente com dígitos e DDI 55; vazio para números fictícios. */
    public static function whatsapp(mixed $value): string
    {
        $digits = self::nationalDigits($value);

        return $digits === null ? '' : '55'.$digits;
    }

    /** DDD + número (10 ou 11 dígitos) ou null quando inválido/fictício. */
    private static function nationalDigits(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value) ?? '';
        if (strlen($digits) >= 12 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) !== 10 && strlen($digits) !== 11) {
            return null;
        }
        $ddd = (int) substr($digits, 0, 2);
        $number = substr($digits, 2);
        // Fixo começa com 2–5; celular tem 9 dígitos e começa com 9.
        $validPrefix = strlen($number) === 9
            ? $number[0] === '9'
            : preg_match('/^[2-5]/', $number) === 1;
        if ($ddd < 11 || $ddd > 99 || ! $validPrefix
            || preg_match('/^9?(\d)\1+$/', $number) === 1
            || in_array($number, ['912345678', '23456789', '987654321'], true)) {
            return null;
        }

        return $digits;
    }
}
