<?php

declare(strict_types=1);

namespace Leporello\Deploy;

/**
 * A webspace's docroot, as a Deploy changes it: over SFTP from the Site's repository, or on the
 * server itself. Paths on the webspace are relative to the docroot.
 */
interface Docroot
{
    /**
     * Runs $commands in order and stops at the first that fails, unless its name starts with `-`.
     *
     * @param list<list<string>> $commands each the name of an sftp command with its option, then its arguments
     * @throws DeployError when a command without a leading `-` failed
     */
    public function run(array $commands): void;

    /**
     * The entries of each folder, without `.` and `..`, sorted.
     *
     * @param list<string> $folders `.` for the docroot
     * @return array<string, list<string>|null> by folder, null where it does not exist
     */
    public function list(array $folders): array;
}
