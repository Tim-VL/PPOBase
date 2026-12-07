<?php declare(strict_types=1);

namespace PPOBase\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1700000012BackfillAdminUserNames extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1700000012;
    }

    public function update(Connection $connection): void
    {
        $displayNameSql = <<<'SQL'
LEFT(
    CASE
        WHEN TRIM(CONCAT_WS(' ', NULLIF(`user`.`first_name`, ''), NULLIF(`user`.`last_name`, ''))) <> ''
            AND `user`.`username` <> ''
            AND LOWER(TRIM(CONCAT_WS(' ', NULLIF(`user`.`first_name`, ''), NULLIF(`user`.`last_name`, '')))) <> LOWER(`user`.`username`)
            THEN CONCAT(
                TRIM(CONCAT_WS(' ', NULLIF(`user`.`first_name`, ''), NULLIF(`user`.`last_name`, ''))),
                ' (', `user`.`username`, ')'
            )
        WHEN TRIM(CONCAT_WS(' ', NULLIF(`user`.`first_name`, ''), NULLIF(`user`.`last_name`, ''))) <> ''
            THEN TRIM(CONCAT_WS(' ', NULLIF(`user`.`first_name`, ''), NULLIF(`user`.`last_name`, '')))
        WHEN `user`.`username` <> '' THEN `user`.`username`
        ELSE `entry`.`user_id`
    END,
    255
)
SQL;

        foreach (['ppobase_activity_log', 'ppobase_stock_booking'] as $table) {
            $connection->executeStatement(
                \sprintf(
                    'UPDATE `%s` AS `entry`
                     INNER JOIN `user` ON `user`.`id` = UNHEX(REPLACE(`entry`.`user_id`, \'-\', \'\'))
                     SET `entry`.`user_name` = %s
                     WHERE `entry`.`user_id` IS NOT NULL
                       AND (`entry`.`user_name` IS NULL OR LOWER(`entry`.`user_name`) = \'admin\')',
                    $table,
                    $displayNameSql
                )
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
