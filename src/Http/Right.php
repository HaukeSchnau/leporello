<?php

declare(strict_types=1);

namespace Leporello\Http;

/** What a panel route asks of whoever calls it. Every route names one in Routes::RIGHTS, and one that names none doesn't exist. */
enum Right
{
    /** Nobody is logged in yet. */
    case Open;

    /** Anyone who is logged in, since it is about nothing but themselves, or tells nothing about Content. */
    case Own;

    /** The account in the address is their own, or they are an admin. */
    case Account;

    /** Whoever may change the Page or file in the address. */
    case Record;

    /** Whoever may change everything that the Change set in the address changes. */
    case ChangeSet;

    /** Anyone who is logged in, and the route itself keeps to what they may read or change: it lists, or takes its records in the body. */
    case Share;

    /** Whoever may change the whole Site. */
    case Site;

    case Admin;
}
