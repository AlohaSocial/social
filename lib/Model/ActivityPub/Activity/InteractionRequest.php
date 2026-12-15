<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model\ActivityPub\Activity;

use JsonSerializable;
use OCA\Social\Model\ActivityPub\ACore;

/**
 * GoToSocial's interaction requests (`LikeRequest`, `ReplyRequest`,
 * `AnnounceRequest`): `object` is the post interacted with, `instrument` the
 * interaction itself, embedded or as its id.
 */
abstract class InteractionRequest extends ACore implements JsonSerializable {
	public const TYPE = '';

	private string $instrument = '';
	private array $instrumentObject = [];
	/** whether the interaction goes out embedded rather than as its id */
	private bool $embedInstrument = false;

	public function __construct($parent = null) {
		parent::__construct($parent);
		$this->setType(static::TYPE);
	}

	#[\Override]
	protected function activityPubContextExtensions(): array {
		$extensions = parent::activityPubContextExtensions();
		$extensions[static::TYPE] = 'gts:' . static::TYPE;

		return $extensions;
	}

	public function getInstrument(): string {
		return $this->instrument;
	}

	public function setInstrument(string $instrument): self {
		$this->instrument = $instrument;

		return $this;
	}

	/** The interaction as embedded, or [] when only its id was sent. */
	public function getInstrumentObject(): array {
		return $this->instrumentObject;
	}

	/**
	 * Sends the interaction embedded, as a request this instance makes has to:
	 * the author's server validates and stores it from there.
	 */
	public function setInstrumentObject(array $instrument): self {
		$this->instrumentObject = $instrument;
		$this->embedInstrument = true;
		$id = $instrument['id'] ?? '';
		$this->instrument = is_string($id) ? $id : '';

		return $this;
	}

	/**
	 * The id a property names: the string itself, an embedded object's `id`,
	 * or the first of a list.
	 */
	public static function idOf(mixed $value): string {
		if (is_string($value)) {
			return $value;
		}
		if (is_array($value)) {
			$id = $value['id'] ?? '';
			if (is_string($id)) {
				return $id;
			}
			if (array_is_list($value)) {
				foreach ($value as $entry) {
					$id = self::idOf($entry);
					if ($id !== '') {
						return $id;
					}
				}
			}
		}

		return '';
	}

	#[\Override]
	public function import(array $data) {
		parent::import($data);
		$instrument = $data['instrument'] ?? '';
		$this->instrumentObject = is_array($instrument) ? $instrument : [];
		$id = is_array($instrument) ? ($instrument['id'] ?? '') : $instrument;
		$this->instrument = is_string($id) ? $id : '';
	}

	#[\Override]
	public function exportAsActivityPub(): array {
		if ($this->embedInstrument && $this->instrumentObject !== []) {
			$this->addEntryArray('instrument', $this->instrumentObject);
		} elseif ($this->instrument !== '') {
			$this->addEntry('instrument', $this->instrument);
		}

		return parent::exportAsActivityPub();
	}

	#[\Override]
	public function jsonSerialize(): array {
		return parent::jsonSerialize();
	}
}
