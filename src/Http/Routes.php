<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Users\Stage;

/**
 * The panel's routes, each with the Right it asks for. PanelApi looks a request up here before anything else runs, so
 * a route that is not in this table answers 404, whatever the code behind it does. Whether an account has the Right is
 * for Users\Access to say. `tests/RightsTest.php` walks the table for every role.
 */
final class Routes
{
    /** By method and shape, with each ID as what it names. A file goes by the shapes of a Page: `media/<id>/…` is `pages/{record}/…`. */
    public const array RIGHTS = [
        'POST login' => Right::Open,
        'POST login/passkey' => Right::Open,
        'POST login/passkey/options' => Right::Open,
        'POST password' => Right::Open,
        'POST password/link' => Right::Open,
        'GET password/reset' => Right::Open,
        'POST password/reset' => Right::Open,

        'GET session' => Right::Own,
        'POST login/totp' => Right::Own,
        'POST logout' => Right::Own,
        'POST password/change' => Right::Own,
        'PUT account/name' => Right::Own,
        'GET security' => Right::Own,
        'POST totp' => Right::Own,
        'POST totp/confirm' => Right::Own,
        'DELETE totp' => Right::Own,
        'POST passkeys' => Right::Own,
        'POST passkeys/options' => Right::Own,
        'DELETE passkeys/{passkey}' => Right::Own,
        'GET schema' => Right::Own,
        'GET editors' => Right::Own,
        'POST media/publish' => Right::Own,
        'POST media/received' => Right::Own,
        'POST media/lost' => Right::Own,

        'GET accounts/{account}/tokens' => Right::Account,
        'POST accounts/{account}/tokens' => Right::Account,
        'PUT accounts/{account}/tokens/{token}' => Right::Account,
        'DELETE accounts/{account}/tokens/{token}' => Right::Account,

        'GET pages' => Right::Share,
        'POST pages' => Right::Share,
        'GET history' => Right::Share,
        'GET search' => Right::Share,
        'GET trash' => Right::Share,
        'GET scheduled' => Right::Share,
        'GET writing' => Right::Share,
        'GET proposals' => Right::Share,
        'GET warnings' => Right::Share,
        'GET media' => Right::Share,
        'PUT media' => Right::Share,
        'POST media/deletion' => Right::Share,
        'POST media/details' => Right::Share,
        'GET pages/{record}/file' => Right::Share,

        'GET pages/{record}' => Right::Record,
        'PUT pages/{record}/file' => Right::Record,
        'POST pages/{record}/version' => Right::Record,
        'GET pages/{record}/preview' => Right::Record,
        'GET pages/{record}/leftovers' => Right::Record,
        'GET pages/{record}/history' => Right::Record,
        'GET pages/{record}/history/{seq}' => Right::Record,
        'GET pages/{record}/history/{seq}/preview' => Right::Record,
        'GET pages/{record}/preview-links' => Right::Record,
        'POST pages/{record}/preview-links' => Right::Record,
        'DELETE pages/{record}/preview-links/{link}' => Right::Record,
        'GET pages/{record}/change-set' => Right::Record,
        'PUT pages/{record}/change-set' => Right::Record,
        'POST pages/{record}/change-set/publish' => Right::Record,
        'POST pages/{record}/change-set/schedule' => Right::Record,
        'POST pages/{record}/change-set/resolve' => Right::Record,
        'POST pages/{record}/change-set/discard' => Right::Record,
        'POST pages/{record}/change-set/restore' => Right::Record,
        'POST pages/{record}/offline' => Right::Record,
        'POST pages/{record}/delete' => Right::Record,
        'GET pages/{record}/revert' => Right::Record,
        'POST pages/{record}/revert' => Right::Record,
        'POST pages/{record}/revert/cancel' => Right::Record,
        'POST trash/{record}' => Right::Record,

        'GET drafts/{set}' => Right::ChangeSet,
        'GET drafts/{set}/preview' => Right::ChangeSet,
        'GET drafts/{set}/online' => Right::ChangeSet,
        'POST drafts/{set}/take' => Right::ChangeSet,
        'PUT scheduled/{set}' => Right::ChangeSet,
        'POST scheduled/{set}/draft' => Right::ChangeSet,
        'GET proposals/{set}' => Right::ChangeSet,
        'GET proposals/{set}/preview/{page}' => Right::ChangeSet,
        'POST proposals/{set}/accept' => Right::ChangeSet,
        'POST proposals/{set}/reject' => Right::ChangeSet,
        'POST proposals/{set}/resolve' => Right::ChangeSet,
        'GET proposals/{set}/preview-links' => Right::ChangeSet,
        'POST proposals/{set}/preview-links' => Right::ChangeSet,
        'DELETE proposals/{set}/preview-links/{link}' => Right::ChangeSet,

        'POST pages/order' => Right::Site,
        'GET forms' => Right::Site,
        'GET forms/{form}/export' => Right::Site,
        'PUT forms/{form}/retention' => Right::Site,
        'DELETE forms/{form}/submissions/{submission}' => Right::Site,

        'GET doctor' => Right::Admin,
        'POST doctor' => Right::Admin,
        'DELETE trash/{record}' => Right::Admin,
        'GET accounts' => Right::Admin,
        'POST accounts' => Right::Admin,
        'PUT accounts/{account}/role' => Right::Admin,
        'POST accounts/{account}/disable' => Right::Admin,
        'POST accounts/{account}/enable' => Right::Admin,
        'POST accounts/{account}/link' => Right::Admin,
        'DELETE accounts/{account}/link' => Right::Admin,
        'POST accounts/{account}/recover' => Right::Admin,
        'GET snapshot-tokens' => Right::Admin,
        'POST snapshot-tokens' => Right::Admin,
        'DELETE snapshot-tokens/{token}' => Right::Admin,
    ];

    /** The routes that a session reaches before its login is done, with the stages that reach them. Every other needs a full session. */
    private const array EARLY = [
        'POST login/totp' => [Stage::SecondFactor],
        'GET session' => [Stage::Full, Stage::SecondFactor, Stage::Enrol],
        'POST logout' => [Stage::Full, Stage::SecondFactor, Stage::Enrol],
        'GET security' => [Stage::Full, Stage::Enrol],
        'POST totp' => [Stage::Full, Stage::Enrol],
        'POST totp/confirm' => [Stage::Full, Stage::Enrol],
        'POST passkeys/options' => [Stage::Full, Stage::Enrol],
        'POST passkeys' => [Stage::Full, Stage::Enrol],
    ];

    /** @return list<Stage> */
    public static function stages(string $route): array
    {
        return self::EARLY[$route] ?? [Stage::Full];
    }
}
