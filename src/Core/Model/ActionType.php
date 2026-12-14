<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

enum ActionType: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';
}
