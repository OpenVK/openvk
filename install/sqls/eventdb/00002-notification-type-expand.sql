ALTER TABLE `notifications` MODIFY `modelAction` smallint(5) UNSIGNED NOT NULL;
ALTER TABLE `notifications` MODIFY `additionalData` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL;
