<?php

declare(strict_types=1);

namespace Noerd\Tests\Support;

use Noerd\Models\NoerdUser;

/**
 * A host's own account model on the noerd guard: a NoerdUser subclass with a
 * table of its own that has NO username column (an operator console). The
 * table is created by the test that uses it.
 */
class ZzConsoleUser extends NoerdUser
{
    protected $table = 'zz_console_users';
}
