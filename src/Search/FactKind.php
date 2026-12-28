<?php

declare(strict_types=1);

namespace Leporello\Search;

/** What a Fact is about. */
enum FactKind
{
    case Day;
    case Time;
    case Phone;
    case Mail;
    case Price;
    case Street;
    case Name;
}
