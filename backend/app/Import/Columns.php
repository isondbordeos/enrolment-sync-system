<?php

declare(strict_types=1);

namespace App\Import;

final class Columns
{
    public const string EMAIL = 'email';

    public const string FIRST_NAME = 'first_name';

    public const string LAST_NAME = 'last_name';

    public const string COURSE_CODE = 'course_code';

    public const string ROLE = 'role';

    public const string STARTS_AT = 'starts_at';

    public const string ENDS_AT = 'ends_at';

    public const string STATUS = 'status';

    public const string SOURCE_UPDATED_AT = 'source_updated_at';

    public const array REQUIRED = [
        self::EMAIL,
        self::FIRST_NAME,
        self::LAST_NAME,
        self::COURSE_CODE,
        self::ROLE,
        self::STARTS_AT,
        self::ENDS_AT,
        self::STATUS,
        self::SOURCE_UPDATED_AT,
    ];
}
