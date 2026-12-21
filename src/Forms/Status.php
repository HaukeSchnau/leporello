<?php

declare(strict_types=1);

namespace Leporello\Forms;

enum Status
{
    /** Stored, and the notification went out or was attempted. */
    case Sent;
    /** A Field breaks its rules. */
    case Invalid;
    /** Sent sooner after the form was shown than a person fills it in. */
    case TooFast;
    /** Its token is forged, or the form was shown more than a day ago. */
    case Stale;
    /** The honeypot was filled in. */
    case Spam;
    /** The client's address or the Site sent as many as the limits allow. */
    case Limited;

    /** What the visitor reads where the form was. */
    public function message(): string
    {
        return match ($this) {
            self::Sent => 'Vielen Dank! Die Nachricht ist angekommen.',
            self::Invalid => 'Bitte die markierten Felder prüfen.',
            self::TooFast => 'Das ging sehr schnell. Bitte einen Moment warten und noch einmal senden.',
            self::Stale => 'Das Formular war zu lange geöffnet. Bitte noch einmal senden.',
            self::Spam => 'Die Nachricht wurde nicht gesendet.',
            self::Limited => 'Gerade kommen zu viele Nachrichten an. Bitte später noch einmal versuchen.',
        };
    }
}
