<?php

declare(strict_types=1);

namespace Mdweb;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function html(int $status, string $html, array $headers = []): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    public static function redirect(string $location): self
    {
        return new self(301, '', ['Location' => $location]);
    }

    public function send(bool $head = false): void
    {
        http_response_code($this->status);
        header('X-Content-Type-Options: nosniff');
        // ほかのサイトの iframe に入れて操作させる(クリックジャッキング)のを防ぐ
        header('X-Frame-Options: SAMEORIGIN');
        // 外部サイトへのリンクで、ページの URL のうちドメインだけを伝える
        header('Referrer-Policy: strict-origin-when-cross-origin');
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if ($this->body !== '' || $this->status === 200) {
            header('Content-Length: ' . strlen($this->body));
        }
        if (!$head) {
            echo $this->body;
        }
    }
}
