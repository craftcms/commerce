<?php

namespace craft\commerce\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\db\Table;

/**
 * m261203_000000_peer_product_draft_permissions migration.
 *
 * Grants the new peer product draft permissions to users and groups that could already act on other users’ drafts:
 * - commerce-viewProductType:{uid} → commerce-viewPeerProductDrafts:{uid} + commerce-savePeerProductDrafts:{uid}
 * - commerce-deleteProductType:{uid} → commerce-deletePeerProductDrafts:{uid}
 */
class m261203_000000_peer_product_draft_permissions extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $productTypeUids = (new Query())
            ->select(['uid'])
            ->from('{{%commerce_producttypes}}')
            ->column($this->db);

        $map = []; // existingPermission => [newPermission, ...]
        foreach ($productTypeUids as $uid) {
            $map[strtolower("commerce-viewProductType:$uid")] = [
                strtolower("commerce-viewPeerProductDrafts:$uid"),
                strtolower("commerce-savePeerProductDrafts:$uid"),
            ];
            $map[strtolower("commerce-deleteProductType:$uid")] = [
                strtolower("commerce-deletePeerProductDrafts:$uid"),
            ];
        }

        foreach ($map as $existingPermission => $newPermissions) {
            $userIds = (new Query())
                ->select(['upu.userId'])
                ->from(['upu' => Table::USERPERMISSIONS_USERS])
                ->innerJoin(['up' => Table::USERPERMISSIONS], '[[up.id]] = [[upu.permissionId]]')
                ->where(['up.name' => $existingPermission])
                ->column($this->db);

            if (empty($userIds)) {
                continue;
            }

            foreach ($newPermissions as $newPermission) {
                $permissionId = (new Query())
                    ->select(['id'])
                    ->from(Table::USERPERMISSIONS)
                    ->where(['name' => $newPermission])
                    ->scalar($this->db);

                if (!$permissionId) {
                    $this->insert(Table::USERPERMISSIONS, ['name' => $newPermission]);
                    $permissionId = $this->db->getLastInsertID(Table::USERPERMISSIONS);
                }

                $existingUserIds = (new Query())
                    ->select(['userId'])
                    ->from(Table::USERPERMISSIONS_USERS)
                    ->where(['permissionId' => $permissionId])
                    ->column($this->db);

                $insert = [];
                foreach (array_diff(array_unique($userIds), $existingUserIds) as $userId) {
                    $insert[] = [$permissionId, $userId];
                }

                if ($insert) {
                    $this->batchInsert(Table::USERPERMISSIONS_USERS, ['permissionId', 'userId'], $insert);
                }
            }
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $schemaVersion = $projectConfig->get('plugins.commerce.schemaVersion', true);

        if (version_compare($schemaVersion, '5.8.0.0', '<')) {
            foreach ($projectConfig->get('users.groups') ?? [] as $uid => $group) {
                $groupPermissions = array_flip($group['permissions'] ?? []);
                $save = false;

                foreach ($map as $existingPermission => $newPermissions) {
                    if (isset($groupPermissions[$existingPermission])) {
                        foreach ($newPermissions as $newPermission) {
                            $groupPermissions[$newPermission] = true;
                        }
                        $save = true;
                    }
                }

                if ($save) {
                    $projectConfig->set("users.groups.$uid.permissions", array_keys($groupPermissions));
                }
            }
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m261203_000000_peer_product_draft_permissions cannot be reverted.\n";
        return false;
    }
}
