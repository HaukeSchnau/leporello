<?php

declare(strict_types=1);

namespace Leporello\Deploy;

use Leporello\SiteFiles;

/**
 * A Deploy to a server that lets nobody in over SFTP: one file to upload there by whatever way it
 * offers, such as its web console, and one command to run there. The command unpacks the release and
 * runs its `leporello deploy`, which does on the server what a Deploy does over SFTP from the preflight
 * on (see Deploy).
 *
 * - **The upload is complete or nothing starts:** gzip's checksum covers every byte, and the folder
 *   `releases/<id>` appears by a rename once tar has unpacked all of it.
 * - **The command can run again.** It ends in the same state, whatever the run before left.
 * - **The archive holds no secret,** and the command neither. The deploy secret is made on the server for
 *   one run, and the first admin gets a one-time link.
 * - **Nothing in it runs as root.** A console often is root, but the docroot belongs to the web server's
 *   user, who could lay a trap there. So root only opens the archive, and the docroot's owner does the rest.
 */
final class Archive
{
    /**
     * Writes the release $id of $site to $file.
     *
     * @param string $docroot the docroot on the server, by its absolute path
     * @param ?string $admin the first admin's address, for an archive that also brings the repository's Content and media to an empty docroot
     * @return array{release: string, archive: string, bytes: int, sha256: string, command: string, rollback: string}
     */
    public static function write(SiteFiles $site, string $id, string $package, string $scratch, string $file, string $docroot, ?string $admin): array
    {
        // They stand in a command for root without quotes, so nothing in them may need any.
        foreach ([[$docroot, '~\A(?:/[\w.-]+)+\z~', 'The docroot is an absolute path'], [basename($file), '~\A\w[\w.-]*\z~', 'The archive\'s file name is'], [$admin ?? 'a', '~\A[\w.+@-]+\z~', 'LEPORELLO_ADMIN_EMAIL is an address']] as [$value, $pattern, $what]) {
            if (preg_match($pattern, $value) !== 1) {
                throw new DeployError("$what of letters, digits and simple punctuation, not $value.");
            }
        }
        $code = $site->code;
        file_put_contents("$scratch/.files", ReleaseFiles::list($code));
        copy("$package/webspace/bootstrap.php", "$scratch/bootstrap.php");
        $listed = ReleaseFiles::below($code, ReleaseFiles::parts($code));
        $own = ['.files', 'bootstrap.php'];
        if ($admin !== null) {
            foreach (['content', 'media'] as $folder) {
                if (is_dir("$code/$folder")) {
                    $listed = [...$listed, ...ReleaseFiles::below($code, [$folder])];
                } else {
                    mkdir("$scratch/$folder");
                    $own[] = $folder;
                }
            }
        }
        file_put_contents("$scratch/list", implode("\n", $listed) . "\n");
        // The Content holds drafts and the Change log.
        if (!@touch($file) || !chmod($file, 0600)) {
            throw new DeployError("$file cannot be written.");
        }
        $process = proc_open(['tar', '-czf', $file, '-C', $scratch, ...$own, '-C', $code, '--no-recursion', '-T', "$scratch/list"], [1 => STDERR, 2 => ['file', "$scratch/tar.log", 'w']], $pipes, null, ['COPYFILE_DISABLE' => '1'] + getenv());
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new DeployError('tar could not write the archive: ' . trim((string) @file_get_contents("$scratch/tar.log")));
        }

        $release = "releases/$id";
        $unpack = "[ -d $release ] || { rm -rf $release.part; mkdir -p $release.part; tar -xzf - -C $release.part; mv $release.part $release; }";
        $email = $admin === null ? '' : "LEPORELLO_ADMIN_EMAIL=$admin ";

        return [
            'release' => $id,
            'archive' => $file,
            'bytes' => (int) filesize($file),
            'sha256' => (string) hash_file('sha256', $file),
            'command' => self::asOwner($docroot, "$unpack; {$email}php $release/vendor/bin/leporello deploy") . ' < ' . basename($file),
            'rollback' => self::asOwner($docroot, 'php releases/$(ls pointers | tail -n 1 | cut -c 10-)/vendor/bin/leporello rollback'),
        ];
    }

    /** A line for sh, without double quotes, which JSON would escape: $script in the docroot, as its owner when root runs it. */
    private static function asOwner(string $docroot, string $script): string
    {
        return "as=; [ $(id -u) != 0 ] || as='runuser -u '$(stat -c %U $docroot)' --'; \$as sh -c 'set -e; cd $docroot; $script'";
    }
}
