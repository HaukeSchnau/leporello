<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A visitor who opens a Page with a form and sends it, as a browser does: the form's hidden inputs
 * come from the Page as served, and the post goes to the same path. Needs Webspace, ApacheWebspace
 * or NginxWebspace.
 */
trait FormVisitor
{
    /**
     * The hidden inputs of the form of $instance, a Section or Embed ID, on the Page at $path.
     *
     * @return array<string, string>
     */
    private function showForm(string $path, string $instance): array
    {
        $page = $this->get($path);
        Assert::assertSame(200, $page['status'], $page['body']);

        return self::hiddenInputs($page['body'], $instance);
    }

    /** @return array<string, string> */
    private static function hiddenInputs(string $html, string $instance): array
    {
        $form = self::formIn($html, $instance);
        preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)">~', $form, $inputs, PREG_SET_ORDER);
        $hidden = [];
        foreach ($inputs as [, $name, $value]) {
            $hidden[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        }
        Assert::assertNotSame([], $hidden, "The form of $instance takes no posts:\n$form");

        return $hidden;
    }

    /** The markup of the form of $instance in $html. */
    private static function formIn(string $html, string $instance): string
    {
        if (preg_match('~<(form|div) class="formular" id="formular-' . preg_quote($instance, '~') . '".*?</\1>~s', $html, $match) !== 1) {
            Assert::fail("The page shows no form for $instance:\n$html");
        }

        return $match[0];
    }

    /**
     * Sends a form as `application/x-www-form-urlencoded`, from the loopback address $from.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function sendForm(string $path, array $fields, array $headers = [], string $from = '127.0.0.1'): array
    {
        return $this->request('POST', $path, ['Content-Type' => 'application/x-www-form-urlencoded', ...$headers], http_build_query($fields), $from);
    }

    /**
     * The stored submissions of the form $name, oldest first.
     *
     * @return list<array<mixed>>
     */
    private function submissions(string $name): array
    {
        $files = glob("$this->site/storage/forms/$name/*.json") ?: [];
        sort($files);

        return array_map(static fn (string $file): array => self::decode((string) file_get_contents($file)), $files);
    }
}
