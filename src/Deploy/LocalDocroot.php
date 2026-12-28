<?php

declare(strict_types=1);

namespace Leporello\Deploy;

/** The docroot on the server this process runs on, for a Deploy from an archive. */
final readonly class LocalDocroot implements Docroot
{
    public function __construct(private string $root) {}

    public function run(array $commands): void
    {
        foreach ($commands as $command) {
            [$name, $first, $second] = [...$command, '', ''];
            $mayFail = str_starts_with($name, '-');
            $done = match (ltrim($name, '-')) {
                'mkdir' => @mkdir("$this->root/$first"),
                'put' => $this->copy($first, "$this->root/$second"),
                'get' => $this->copy("$this->root/$first", $second),
                'rename' => @rename("$this->root/$first", "$this->root/$second"),
                'rm' => @unlink("$this->root/$first"),
                'rmdir' => @rmdir("$this->root/$first"),
                'chmod' => @chmod("$this->root/$second", (int) octdec($first)),
                default => throw new \LogicException("$name is no command of a Deploy on the server."),
            };
            if (!$done && !$mayFail) {
                throw new DeployError("$name $first failed: " . (error_get_last()['message'] ?? 'no reason given') . '.');
            }
        }
    }

    public function list(array $folders): array
    {
        $listed = [];
        foreach ($folders as $folder) {
            $names = @scandir("$this->root/$folder");
            $listed[$folder] = $names === false ? null : array_values(array_diff($names, ['.', '..']));
        }

        return $listed;
    }

    /** Deletes a folder with all it holds, or nothing when there is none. A link goes, not what it leads to. */
    public function delete(string $folder): void
    {
        $path = "$this->root/$folder";
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $this->delete("$folder/$entry");
        }
        @rmdir($path);
    }

    /** Copies a file with its mode, which it has before it holds a byte, since it may be a secret. */
    private function copy(string $from, string $to): bool
    {
        $mode = @fileperms($from);

        return $mode !== false && @touch($to) && @chmod($to, $mode & 0777) && @copy($from, $to);
    }
}
