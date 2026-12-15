<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * `social_emoji_remote`: the custom emoji of other servers, one row per
 * domain and shortcode as Mastodon's `custom_emojis` keeps them, naming the
 * cached copy of the picture this instance serves (`RemoteEmoji`).
 */
class Version1000Date20261215080001 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array<string, mixed> $options
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable(CoreRequestBuilder::TABLE_EMOJI_REMOTE)) {
			return null;
		}

		$table = $schema->createTable(CoreRequestBuilder::TABLE_EMOJI_REMOTE);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		// the authority of the objects that carry it, lower-cased
		$table->addColumn('domain', Types::STRING, ['length' => 255, 'notnull' => true]);
		// lower-cased, so a domain's `:Blob:` and `:blob:` are one emoji on every database
		$table->addColumn('shortcode', Types::STRING, ['length' => 64, 'notnull' => true]);
		// the `Emoji` object's own id, where its tag names one
		$table->addColumn('uri', Types::TEXT, ['notnull' => false]);
		// the picture on the emoji's own server: what is fetched, never what a client is given
		$table->addColumn('image_url', Types::TEXT, ['notnull' => false]);
		// the md5 of the id of the `social_cache_doc` row caching that picture
		$table->addColumn('doc_id_prim', Types::STRING, ['length' => 32, 'notnull' => true]);
		$table->addColumn('disabled', Types::BOOLEAN, ['default' => false, 'notnull' => false]);
		// unix seconds: when the row was made, and when the origin says the picture last changed
		$table->addColumn('created_at', Types::BIGINT, ['default' => 0, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('updated_at', Types::BIGINT, ['default' => 0, 'notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id']);
		// a page's emoji are read by domain and shortcode, and a domain purge by domain
		$table->addUniqueIndex(['domain', 'shortcode'], 'social_emr_ds');

		return $schema;
	}
}
