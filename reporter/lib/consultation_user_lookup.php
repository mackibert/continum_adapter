<?php
declare(strict_types=1);

function consultationUserJoinSql(bool $mysql = true): string
{
    $userId = $mysql
        ? "TRIM(CAST(c.userid AS CHAR)) REGEXP '^[0-9]+$'"
        : "TRIM(CAST(c.userid AS TEXT)) <> '' AND TRIM(CAST(c.userid AS TEXT)) NOT GLOB '*[^0-9]*'";
    $uidCast = $mysql
        ? 'CAST(TRIM(CAST(c.userid AS CHAR)) AS UNSIGNED)'
        : 'CAST(TRIM(CAST(c.userid AS TEXT)) AS INTEGER)';
    return "LEFT JOIN user u_by_id ON u_by_id.id = c.userid
        LEFT JOIN user u_by_uid ON u_by_uid.uid = CASE WHEN $userId THEN $uidCast ELSE NULL END
            AND u_by_id.uid IS NULL";
}

function consultationUserSelectSql(): string
{
    $fields = ['firstname', 'lastname', 'email', 'city', 'country'];
    return implode(', ', array_map(
        static fn(string $field): string => "CASE WHEN u_by_id.uid IS NOT NULL THEN u_by_id.`$field` ELSE u_by_uid.`$field` END AS `$field`",
        $fields
    ));
}
