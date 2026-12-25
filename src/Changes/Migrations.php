<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\ContentError;
use Leporello\TestHooks;

/**
 * The content format steps a release ships: one file per step in the package's `migrations/` folder,
 * named after it, such as `0002-bild-unterschrift.php`. Each file returns
 *
 *     [
 *         'from' => 1, 'to' => 2,
 *         'up'       => fn (\stdClass $page, ?\stdClass $was): \stdClass => …,
 *         'down'     => fn (\stdClass $page): \stdClass => …,
 *         'upPath'   => fn (string $field, ?\stdClass $page, ?string $id): ?string => …,
 *         'downPath' => fn (string $field, ?\stdClass $page, ?string $id): ?string => …,
 *     ]
 *
 * `up` and `down` turn a whole Page, as its `page.json` decodes, into the Page at the other format.
 * Each gets its own copy and may change it. After a rollback, `up` also gets the Page as it was before
 * that, to put back what the older format had no place for. `upPath` and `downPath` rewrite a Field path of a pending
 * Change set, given its Page as it was before the step, or null, and that Page's ID. They answer null for
 * a path the other format has no place for. On the way up its change then goes, and so does a set that held
 * nothing else. On the way down the whole set is set aside until the way up (Migration::SET_ASIDE). A pending
 * change to a media file never reaches them: a step migrates Pages, and media files keep their Fields.
 *
 * A step that cannot be reversed, which only a major ships, has null for both `down` and `downPath`.
 * Content goes back past it only by restoring the snapshot a Deploy took before it.
 *
 * The format a release needs is the highest one its steps reach, 1 when it ships none.
 *
 * @phpstan-type Definition array{name: string, up: \Closure, down: ?\Closure, upPath: \Closure, downPath: ?\Closure}
 */
final readonly class Migrations
{
    /** @param array<int, Definition> $steps by the format each step goes up to */
    private function __construct(private array $steps) {}

    /** The steps this release ships. */
    public static function shipped(): self
    {
        /** @var array<string, self> $loaded */
        static $loaded = [];
        $folder = TestHooks::migrations() ?? dirname(__DIR__, 2) . '/migrations';

        return $loaded[$folder] ??= self::in($folder);
    }

    private static function in(string $folder): self
    {
        $steps = [];
        foreach (glob("$folder/*.php") ?: [] as $file) {
            $name = basename($file, '.php');
            $step = (static fn () => require $file)();
            $closures = ['up', 'upPath', ...(is_array($step) && ($step['down'] ?? null) === null && ($step['downPath'] ?? null) === null ? [] : ['down', 'downPath'])];
            if (
                !is_array($step) || !is_int($step['from'] ?? null) || ($step['to'] ?? null) !== $step['from'] + 1
                || array_filter($closures, static fn (string $key) => !($step[$key] ?? null) instanceof \Closure) !== []
            ) {
                throw new \UnexpectedValueException("The migration $name must return from, to = from + 1, up, down, upPath and downPath, with down and downPath both null when it cannot be reversed.");
            }
            if (isset($steps[$step['to']])) {
                throw new \UnexpectedValueException("The migrations {$steps[$step['to']]['name']} and $name both go to format {$step['to']}.");
            }
            /** @var array{to: int, up: \Closure, down: ?\Closure, upPath: \Closure, downPath: ?\Closure} $step */
            $steps[$step['to']] = ['name' => $name, 'up' => $step['up'], 'down' => $step['down'], 'upPath' => $step['upPath'], 'downPath' => $step['downPath']];
        }
        ksort($steps);
        if ($steps !== [] && array_keys($steps) !== range(2, count($steps) + 1)) {
            throw new \UnexpectedValueException('The migrations must go up from format 1 one step at a time.');
        }

        return new self($steps);
    }

    public function format(): int
    {
        return $this->steps === [] ? 1 : (int) array_key_last($this->steps);
    }

    /**
     * The step between two neighbouring formats, up or down.
     *
     * @throws IrreversibleMigration when the step goes down and its migration cannot
     */
    public function step(int $from, int $to): Migration
    {
        $definition = abs($to - $from) === 1 ? $this->steps[max($from, $to)] ?? null : null;
        if ($definition === null) {
            throw new ContentError("This release has no migration from format $from to $to.");
        }
        $up = $to > $from;
        $page = $up ? $definition['up'] : $definition['down'];
        $path = $up ? $definition['upPath'] : $definition['downPath'];
        if ($page === null || $path === null) {
            throw new IrreversibleMigration("The migration {$definition['name']} cannot be reversed.");
        }

        return new Migration($definition['name'], $from, $to, $page, $path);
    }
}
