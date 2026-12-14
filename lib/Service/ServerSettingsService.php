<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Exceptions\SocialAppConfigException;

/**
 * The instance-wide settings an administrator can change from the settings
 * page, and the bounds each one is held to, in one place so the page, the
 * endpoint and the tests agree. Each is an app config key, settable with
 * `occ config:app:set` too.
 */
class ServerSettingsService {
	/** The longest an instance description may be; Mastodon's own ceiling. */
	public const MAX_DESCRIPTION = 10000;

	/** Megabytes; past this a picture is a video, and past ten gigabytes a mistake. */
	public const MAX_SIZE_MB = 10240;

	/** Megabytes; a hundred gigabytes is past anything a peer will accept. */
	public const MAX_VIDEO_SIZE_MB = 102400;

	/** Inbox requests per origin host per minute; 0 disables the throttle. */
	public const MAX_INBOX_THROTTLE = 100000;

	/**
	 * The longest edge a stored picture may be held to. Below the minimum it
	 * is a thumbnail rather than a photograph; above the maximum it is not a
	 * ceiling anybody's camera reaches.
	 */
	public const MIN_IMAGE_EDGE = 480;
	public const MAX_IMAGE_EDGE = 16384;

	/** Past this far down, a re-encoded photograph is visibly worse. */
	public const MIN_IMAGE_QUALITY = 40;

	/** The keys the About this server card writes, in the order it shows them. */
	public const ABOUT_KEYS = [
		ConfigService::SOCIAL_EXTENDED_DESCRIPTION,
		ConfigService::CONTACT_EMAIL,
		ConfigService::SOCIAL_CONTACT_ACCOUNT,
	];

	/** The keys the Server card writes, in the order it shows them. */
	public const KEYS = [
		ConfigService::SOCIAL_MAX_SIZE,
		ConfigService::SOCIAL_MAX_VIDEO_SIZE,
		ConfigService::SOCIAL_IMAGE_MAX_EDGE,
		ConfigService::SOCIAL_IMAGE_QUALITY,
		ConfigService::SOCIAL_VIDEO_TRANSCODE,
		ConfigService::SOCIAL_VIDEO_MAX_HEIGHT,
		ConfigService::SOCIAL_VIDEO_LADDER,
		ConfigService::SOCIAL_VIDEO_LADDER_HEIGHTS,
		ConfigService::SOCIAL_VIDEO_QUOTA,
		ConfigService::SOCIAL_NSFW_POLICY,
		ConfigService::SOCIAL_INBOX_THROTTLE,
		ConfigService::SOCIAL_SECURE_MODE,
		ConfigService::SOCIAL_PUBLISH_BLOCKS,
		ConfigService::SOCIAL_SELF_SIGNED,
		ConfigService::SOCIAL_HIDE_INSTANCE_COUNTS,
		ConfigService::SOCIAL_BREAK_REMINDER_MINUTES,
	];

	/** 480p is the floor worth converting to; 4K is the ceiling worth storing. */
	private const MIN_VIDEO_HEIGHT = 240;
	private const MAX_VIDEO_HEIGHT = 2160;

	public function __construct(
		private ConfigService $configService,
		private ActorsRequest $actorsRequest,
	) {
	}

	/**
	 * What stands now, typed the way the page and the endpoint hand it back.
	 *
	 * @return array{
	 *     contact_email: string,
	 *     contact_account: string,
	 *     extended_description: string,
	 *     max_size: int,
	 *     max_video_size: int,
	 *     image_max_edge: int,
	 *     image_quality: int,
	 *     video_transcode: bool,
	 *     video_max_height: int,
	 *     video_ladder: bool,
	 *     video_ladder_heights: string,
	 *     video_quota: int,
	 *     nsfw_policy: string,
	 *     inbox_throttle: int,
	 *     secure_mode: bool,
	 *     publish_blocks: bool,
	 *     allow_self_signed: bool,
	 *     hide_instance_counts: bool,
	 *     break_reminder_minutes: int
	 * }
	 */
	public function current(): array {
		$contactAccount = '';
		$contactUserId = (string)$this->configService->getAppValue(ConfigService::SOCIAL_CONTACT_ACCOUNT);
		if ($contactUserId !== '') {
			try {
				$actor = $this->actorsRequest->getFromUserId($contactUserId);
				if ($actor->isLocal()) {
					$contactAccount = $actor->getPreferredUsername();
				}
			} catch (ActorDoesNotExistException|SocialAppConfigException $e) {
				// an account removed since the setting was saved is no contact; the
				// administrator can choose another
			}
		}

		return [
			ConfigService::CONTACT_EMAIL => (string)$this->configService->getAppValue(ConfigService::CONTACT_EMAIL),
			ConfigService::SOCIAL_CONTACT_ACCOUNT => $contactAccount,
			ConfigService::SOCIAL_EXTENDED_DESCRIPTION
				=> (string)$this->configService->getAppValue(ConfigService::SOCIAL_EXTENDED_DESCRIPTION),
			ConfigService::SOCIAL_MAX_SIZE => $this->configService->getAppValueInt(ConfigService::SOCIAL_MAX_SIZE),
			ConfigService::SOCIAL_MAX_VIDEO_SIZE
				=> $this->configService->getAppValueInt(ConfigService::SOCIAL_MAX_VIDEO_SIZE),
			ConfigService::SOCIAL_IMAGE_MAX_EDGE
				=> $this->configService->getAppValueInt(ConfigService::SOCIAL_IMAGE_MAX_EDGE),
			ConfigService::SOCIAL_IMAGE_QUALITY
				=> $this->configService->getAppValueInt(ConfigService::SOCIAL_IMAGE_QUALITY),
			ConfigService::SOCIAL_VIDEO_TRANSCODE
				=> $this->configService->getAppValueBool(ConfigService::SOCIAL_VIDEO_TRANSCODE),
			ConfigService::SOCIAL_VIDEO_MAX_HEIGHT
				=> $this->configService->getAppValueInt(ConfigService::SOCIAL_VIDEO_MAX_HEIGHT),
			ConfigService::SOCIAL_VIDEO_LADDER
				=> $this->configService->getAppValueBool(ConfigService::SOCIAL_VIDEO_LADDER),
			ConfigService::SOCIAL_VIDEO_LADDER_HEIGHTS
				=> (string)$this->configService->getAppValue(ConfigService::SOCIAL_VIDEO_LADDER_HEIGHTS),
			ConfigService::SOCIAL_VIDEO_QUOTA
				=> $this->configService->getAppValueInt(ConfigService::SOCIAL_VIDEO_QUOTA),
			ConfigService::SOCIAL_NSFW_POLICY
				=> (string)$this->configService->getAppValue(ConfigService::SOCIAL_NSFW_POLICY),
			ConfigService::SOCIAL_INBOX_THROTTLE
				=> $this->configService->getAppValueInt(ConfigService::SOCIAL_INBOX_THROTTLE),
			// the two switches other code reads as `=== '1'`, and the one it
			// reads leniently, all answer through the same lenient reader here
			ConfigService::SOCIAL_SECURE_MODE => $this->configService->getAppValueBool(ConfigService::SOCIAL_SECURE_MODE),
			ConfigService::SOCIAL_PUBLISH_BLOCKS
				=> $this->configService->getAppValueBool(ConfigService::SOCIAL_PUBLISH_BLOCKS),
			ConfigService::SOCIAL_SELF_SIGNED => $this->configService->getAppValueBool(ConfigService::SOCIAL_SELF_SIGNED),
			ConfigService::SOCIAL_HIDE_INSTANCE_COUNTS
				=> $this->configService->getAppValueBool(ConfigService::SOCIAL_HIDE_INSTANCE_COUNTS),
			ConfigService::SOCIAL_BREAK_REMINDER_MINUTES => $this->configService->getBreakReminderMinutes(),
		];
	}

	/**
	 * What the About this server card writes: the description, and who to
	 * contact. Validated and written together, or not at all.
	 *
	 * @param string $extendedDescription what this server is, shown on the About page and to Mastodon apps
	 * @param string $contactEmail empty, or an address
	 * @param string $contactAccount the preferred username of a local account, or empty to clear
	 *
	 * @return array what current() answers afterwards
	 * @throws SettingRefusedException naming the field that was refused, with its code
	 */
	public function saveAbout(string $extendedDescription, string $contactEmail, string $contactAccount = ''): array {
		$contactEmail = trim($contactEmail);
		if ($contactEmail !== '' && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
			throw new SettingRefusedException('contact_email is not an email address', 'setting-not-email', null, ['field' => 'contact_email']);
		}
		if (strlen($contactEmail) > 255) {
			throw new SettingRefusedException('contact_email is too long', 'setting-too-long', null, ['field' => 'contact_email', 'max' => 255]);
		}

		$contactAccount = trim(ltrim(trim($contactAccount), '@'));
		$contactUserId = '';
		if ($contactAccount !== '') {
			try {
				$actor = $this->actorsRequest->getFromUsername($contactAccount);
			} catch (ActorDoesNotExistException|SocialAppConfigException $e) {
				throw new SettingRefusedException('contact_account must be a local Social account', 'setting-not-local-account', $e, ['field' => 'contact_account']);
			}
			if (!$actor->isLocal() || $actor->getUserId() === '') {
				throw new SettingRefusedException('contact_account must be a local Social account', 'setting-not-local-account', null, ['field' => 'contact_account']);
			}
			$contactUserId = $actor->getUserId();
		}

		$extendedDescription = trim($extendedDescription);
		if (mb_strlen($extendedDescription) > self::MAX_DESCRIPTION) {
			throw new SettingRefusedException(
				'extended_description is longer than ' . self::MAX_DESCRIPTION . ' characters',
				'setting-too-long', null, ['field' => 'extended_description', 'max' => self::MAX_DESCRIPTION]
			);
		}

		$this->configService->setAppValue(ConfigService::SOCIAL_EXTENDED_DESCRIPTION, $extendedDescription);
		$this->configService->setAppValue(ConfigService::CONTACT_EMAIL, $contactEmail);
		$this->configService->setAppValue(ConfigService::SOCIAL_CONTACT_ACCOUNT, $contactUserId);

		return $this->current();
	}

	/**
	 * Validates every value of the Server card and writes them all, or none, so
	 * the administrator never has to guess which took.
	 *
	 * @param int $maxSize megabytes, 1 to MAX_SIZE_MB
	 * @param int $maxVideoSize megabytes, 1 to MAX_VIDEO_SIZE_MB
	 * @param int $videoQuota megabytes of video one account may keep; 0 is no quota
	 * @param string $nsfwPolicy what to do with sensitive media for readers who have not chosen
	 * @param int $inboxThrottle requests per host per minute, 0 to MAX_INBOX_THROTTLE
	 * @param bool $hideCounts leave the account and post counts out of the public instance metadata
	 * @param int $breakReminderMinutes minutes of continuous use before the apps suggest a break, 0 to BREAK_REMINDER_MAX_MINUTES; 0 is off
	 *
	 * @return array what current() answers afterwards
	 * @throws SettingRefusedException naming the field that was refused, with its code
	 */
	public function save(
		int $maxSize,
		int $maxVideoSize,
		int $imageMaxEdge,
		int $imageQuality,
		bool $videoTranscode,
		int $videoMaxHeight,
		bool $videoLadder,
		string $videoLadderHeights,
		int $videoQuota,
		string $nsfwPolicy,
		int $inboxThrottle,
		bool $secureMode,
		bool $publishBlocks,
		bool $allowSelfSigned,
		bool $hideCounts = false,
		int $breakReminderMinutes = ConfigService::BREAK_REMINDER_DEFAULT_MINUTES,
	): array {
		if ($maxSize < 1 || $maxSize > self::MAX_SIZE_MB) {
			throw new SettingRefusedException(
				'max_size must be between 1 and ' . self::MAX_SIZE_MB . ' MB',
				'setting-out-of-range', null, ['field' => 'max_size', 'min' => 1, 'max' => self::MAX_SIZE_MB]
			);
		}
		if ($maxVideoSize < 1 || $maxVideoSize > self::MAX_VIDEO_SIZE_MB) {
			throw new SettingRefusedException(
				'max_video_size must be between 1 and ' . self::MAX_VIDEO_SIZE_MB . ' MB',
				'setting-out-of-range', null, ['field' => 'max_video_size', 'min' => 1, 'max' => self::MAX_VIDEO_SIZE_MB]
			);
		}
		// 0 is "store every upload exactly as it arrived", which is the default
		// and the only value that loses nothing
		if ($imageMaxEdge !== 0 && ($imageMaxEdge < self::MIN_IMAGE_EDGE || $imageMaxEdge > self::MAX_IMAGE_EDGE)) {
			throw new SettingRefusedException(
				'image_max_edge must be 0, or between ' . self::MIN_IMAGE_EDGE . ' and ' . self::MAX_IMAGE_EDGE . ' pixels',
				'setting-zero-or-range', null, ['field' => 'image_max_edge', 'min' => self::MIN_IMAGE_EDGE, 'max' => self::MAX_IMAGE_EDGE]
			);
		}

		if ($imageQuality < self::MIN_IMAGE_QUALITY || $imageQuality > 100) {
			throw new SettingRefusedException(
				'image_quality must be between ' . self::MIN_IMAGE_QUALITY . ' and 100',
				'setting-out-of-range', null, ['field' => 'image_quality', 'min' => self::MIN_IMAGE_QUALITY, 'max' => 100]
			);
		}

		if ($videoMaxHeight < self::MIN_VIDEO_HEIGHT || $videoMaxHeight > self::MAX_VIDEO_HEIGHT) {
			throw new SettingRefusedException(
				'video_max_height must be between ' . self::MIN_VIDEO_HEIGHT
				. ' and ' . self::MAX_VIDEO_HEIGHT . ' pixels',
				'setting-out-of-range', null, ['field' => 'video_max_height', 'min' => self::MIN_VIDEO_HEIGHT, 'max' => self::MAX_VIDEO_HEIGHT]
			);
		}

		// Cleaned rather than refused, since typed lists go wrong in the commas:
		// entries that are not a height in range are dropped, and only a list
		// with nothing usable left is refused.
		$heights = [];
		foreach (explode(',', $videoLadderHeights) as $part) {
			$height = (int)trim($part);
			if ($height >= VideoLadderService::MIN_HEIGHT && $height <= VideoLadderService::MAX_HEIGHT) {
				$heights[] = $height;
			}
		}
		$heights = array_values(array_unique($heights));
		sort($heights);
		if ($heights === []) {
			throw new SettingRefusedException(
				'video_ladder_heights must be a comma-separated list of heights between '
				. VideoLadderService::MIN_HEIGHT . ' and ' . VideoLadderService::MAX_HEIGHT,
				'setting-heights', null,
				['field' => 'video_ladder_heights', 'min' => VideoLadderService::MIN_HEIGHT, 'max' => VideoLadderService::MAX_HEIGHT]
			);
		}

		// 0 is "no quota", the default
		if ($videoQuota < 0 || $videoQuota > VideoQuotaService::MAX_QUOTA_MB) {
			throw new SettingRefusedException(
				'video_quota must be 0, or a size in MB up to ' . VideoQuotaService::MAX_QUOTA_MB,
				'setting-zero-or-range', null, ['field' => 'video_quota', 'min' => 1, 'max' => VideoQuotaService::MAX_QUOTA_MB]
			);
		}

		// Refused rather than cleaned, unlike the ladder heights: a choice from
		// three, so anything else is a client error, not a typo.
		if (!in_array($nsfwPolicy, SensitiveMediaService::POLICIES, true)) {
			throw new SettingRefusedException(
				'nsfw_policy must be one of ' . implode(', ', SensitiveMediaService::POLICIES),
				'setting-not-choice', null, ['field' => 'nsfw_policy', 'choices' => implode(', ', SensitiveMediaService::POLICIES)]
			);
		}

		if ($inboxThrottle < 0 || $inboxThrottle > self::MAX_INBOX_THROTTLE) {
			throw new SettingRefusedException(
				'inbox_throttle must be between 0 and ' . self::MAX_INBOX_THROTTLE,
				'setting-out-of-range', null, ['field' => 'inbox_throttle', 'min' => 0, 'max' => self::MAX_INBOX_THROTTLE]
			);
		}

		// 0 is "never suggest a break", which is how the reminder is turned off
		if ($breakReminderMinutes < 0 || $breakReminderMinutes > ConfigService::BREAK_REMINDER_MAX_MINUTES) {
			throw new SettingRefusedException(
				'break_reminder_minutes must be between 0 and ' . ConfigService::BREAK_REMINDER_MAX_MINUTES,
				'setting-out-of-range', null,
				['field' => 'break_reminder_minutes', 'min' => 0, 'max' => ConfigService::BREAK_REMINDER_MAX_MINUTES]
			);
		}

		$this->configService->setAppValue(ConfigService::SOCIAL_MAX_SIZE, (string)$maxSize);
		$this->configService->setAppValue(ConfigService::SOCIAL_MAX_VIDEO_SIZE, (string)$maxVideoSize);
		$this->configService->setAppValue(ConfigService::SOCIAL_IMAGE_MAX_EDGE, (string)$imageMaxEdge);
		$this->configService->setAppValue(ConfigService::SOCIAL_IMAGE_QUALITY, (string)$imageQuality);
		$this->configService->setAppValue(
			ConfigService::SOCIAL_VIDEO_TRANSCODE, $videoTranscode ? '1' : '0'
		);
		$this->configService->setAppValue(ConfigService::SOCIAL_VIDEO_MAX_HEIGHT, (string)$videoMaxHeight);
		$this->configService->setAppValue(ConfigService::SOCIAL_VIDEO_LADDER, $videoLadder ? '1' : '0');
		$this->configService->setAppValue(
			ConfigService::SOCIAL_VIDEO_LADDER_HEIGHTS, implode(',', $heights)
		);
		$this->configService->setAppValue(ConfigService::SOCIAL_VIDEO_QUOTA, (string)$videoQuota);
		$this->configService->setAppValue(ConfigService::SOCIAL_NSFW_POLICY, $nsfwPolicy);
		$this->configService->setAppValue(ConfigService::SOCIAL_INBOX_THROTTLE, (string)$inboxThrottle);
		// written as the literal `1`/`0`: AuthorizedFetchService and the
		// domain-blocks route compare against '1', not against "truthy"
		$this->configService->setAppValue(ConfigService::SOCIAL_SECURE_MODE, $secureMode ? '1' : '0');
		$this->configService->setAppValue(ConfigService::SOCIAL_PUBLISH_BLOCKS, $publishBlocks ? '1' : '0');
		$this->configService->setAppValue(ConfigService::SOCIAL_SELF_SIGNED, $allowSelfSigned ? '1' : '0');
		$this->configService->setAppValue(ConfigService::SOCIAL_HIDE_INSTANCE_COUNTS, $hideCounts ? '1' : '0');
		$this->configService->setAppValue(ConfigService::SOCIAL_BREAK_REMINDER_MINUTES, (string)$breakReminderMinutes);

		return $this->current();
	}
}
