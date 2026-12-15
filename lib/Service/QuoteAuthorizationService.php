<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Atproto\Reader\BlueskyIds;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\HostBreakerRequest;
use OCA\Social\Db\QuoteGrantRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\Object\QuoteAuthorization;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Tools\Exceptions\RequestContentException;
use OCA\Social\Tools\Exceptions\RequestNetworkException;
use OCA\Social\Tools\Exceptions\RequestServerException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Decides whether a quote that arrives from another server is approved, as
 * FEP-044f and Mastodon 4.5 do, instead of believing the `quoteAuthorization`
 * it carries: any server can name an approval nobody gave.
 *
 * - A quote of one of our posts is decided here: by a grant this instance
 *   gave (`social_quote_grant`), else by the post's policy, which is what
 *   Mastodon does for its own posts whatever the quoting server asked.
 * - A quote of another server's post carrying a `quoteAuthorization` is
 *   pending until the stamp is dereferenced and checked (`verify()`, in the
 *   stream queue, never in the inbox request): served by the quoted post's
 *   server, a `QuoteAuthorization` attributed to the quoted post's author,
 *   naming the quoting post as `interactingObject` and the quoted post as
 *   `interactionTarget`. The answer is kept as the quote's state.
 * - A quote without one stays as it is: pending, unless it quotes its own
 *   author (`Stream::exportQuoteAsLocal()`).
 */
class QuoteAuthorizationService {
	private FetchHostBreaker $breaker;

	public function __construct(
		private StreamRequest $streamRequest,
		private QuoteGrantRequest $quoteGrantRequest,
		private FollowsRequest $followsRequest,
		private CurlService $curlService,
		private LoggerInterface $logger,
		HostBreakerRequest $hostBreakerRequest,
	) {
		$this->breaker = new FetchHostBreaker($hostBreakerRequest);
	}

	/**
	 * Sets the state of a quote another server sent, before it is stored.
	 *
	 * @return ?bool whether its stamp is to be checked by `verify()`; null
	 *               for a post this does not judge (ours, one quoting
	 *               nothing, one from Bluesky), whose state is left alone
	 */
	public function assess(Stream $note): ?bool {
		if ($note->isLocal() || $note->getQuote() === '' || BlueskyIds::isPostId($note->getId())) {
			return null;
		}

		try {
			$quoted = $this->streamRequest->getStreamById($note->getQuote());
		} catch (StreamNotFoundException $e) {
			$quoted = null;
		}

		if ($quoted !== null && $quoted->isLocal()) {
			$note->setQuoteState($this->localDecision($note, $quoted));

			return false;
		}

		$authorization = $note->getQuoteAuthorization();
		if ($authorization === '') {
			$note->setQuoteState('');

			return false;
		}

		$note->setQuoteState(Stream::QUOTE_PENDING);

		// only the quoted post's own server can approve a quote of it
		return self::sameHost($authorization, $note->getQuote());
	}

	/**
	 * Mastodon's rule for a quote of one of its own posts: the post's author
	 * decides, through a grant already given or the policy as it stands.
	 */
	private function localDecision(Stream $note, Stream $quoted): string {
		if ($this->quoteGrantRequest->get($quoted->getId(), $note->getId()) !== null) {
			return Stream::QUOTE_ACCEPTED;
		}

		return $quoted->mayBeQuotedBy($note->getAttributedTo(), $this->follows($note->getAttributedTo(), $quoted))
			? Stream::QUOTE_ACCEPTED
			: Stream::QUOTE_REJECTED;
	}

	private function follows(string $actorId, Stream $quoted): bool {
		if ($actorId === '' || $quoted->getAttributedTo() === '') {
			return false;
		}

		try {
			return $this->followsRequest->getByPersons($actorId, $quoted->getAttributedTo())->isAccepted();
		} catch (Throwable $e) {
			return false;
		}
	}

	/**
	 * Until when the server of a quote's stamp is behind the breaker, 0 when
	 * it is not, so the check waits without spending a try.
	 */
	public function heldUntil(string $quotingId): int {
		try {
			$authorization = $this->streamRequest->getStreamById($quotingId)->getQuoteAuthorization();
		} catch (StreamNotFoundException $e) {
			return 0;
		}

		return ($authorization === '') ? 0 : $this->breaker->openUntil(ConfigService::authorityOf($authorization));
	}

	/**
	 * Checks the stamp of a stored quote whose state is still `pending`, and
	 * stores the answer: `accepted` when every check holds, `rejected` when
	 * the stamp is gone (404, 410), unchanged when it names something else.
	 *
	 * @return bool false when it could not be decided yet and is to be asked
	 *              again: the quoted post is not here, or the stamp's server
	 *              did not answer
	 */
	public function verify(string $quotingId): bool {
		try {
			$note = $this->streamRequest->getStreamById($quotingId);
		} catch (StreamNotFoundException $e) {
			return true;
		}

		$authorization = $note->getQuoteAuthorization();
		if ($note->getQuoteState() !== Stream::QUOTE_PENDING || $authorization === '') {
			return true;
		}

		try {
			$quoted = $this->streamRequest->getStreamById($note->getQuote());
		} catch (StreamNotFoundException $e) {
			// its author is what the stamp is checked against: the quoted post
			// is fetched by the same queue, so this is asked again
			return false;
		}

		$host = ConfigService::authorityOf($authorization);
		if ($this->breaker->openUntil($host) > 0) {
			return false;
		}

		try {
			$document = $this->curlService->retrieveObject($authorization);
			$this->breaker->close($host);
			CurlService::servedAsActivityPub($document, $authorization);
		} catch (RequestContentException $e) {
			if (in_array($e->getCode(), [404, 410], true)) {
				$this->decide($note, Stream::QUOTE_REJECTED);

				return true;
			}

			return false;
		} catch (RequestNetworkException $e) {
			$this->breaker->open($host);

			return false;
		} catch (RequestServerException $e) {
			// the server answered: an answer about this one address
			return false;
		} catch (Throwable $e) {
			// not JSON, not ActivityPub, too large: asking again gets the same
			$this->logger->info('a quote authorization could not be read', [
				'quote' => $note->getId(), 'authorization' => $authorization, 'exception' => $e,
			]);

			return true;
		}

		if (self::matches($document, $authorization, $note, $quoted)) {
			$this->decide($note, Stream::QUOTE_ACCEPTED);
		} else {
			$this->logger->notice('a quote authorization does not approve the quote that names it', [
				'quote' => $note->getId(), 'authorization' => $authorization,
			]);
		}

		return true;
	}

	/**
	 * FEP-044f's conditions for a stamp to approve one quote.
	 *
	 * @param array<mixed> $document
	 */
	public static function matches(array $document, string $authorization, Stream $note, Stream $quoted): bool {
		$type = $document['type'] ?? '';
		$types = is_array($type) ? $type : [$type];
		$attributedTo = self::idOf($document['attributedTo'] ?? null);

		return in_array(QuoteAuthorization::TYPE, $types, true)
			&& self::idOf($document['id'] ?? null) === $authorization
			&& $attributedTo !== ''
			&& $attributedTo === $quoted->getAttributedTo()
			&& self::sameHost($authorization, $attributedTo)
			&& self::idOf($document['interactingObject'] ?? null) === $note->getId()
			&& self::idOf($document['interactionTarget'] ?? null) === $quoted->getId();
	}

	private function decide(Stream $note, string $state): void {
		$note->setQuoteState($state);
		$this->streamRequest->updateDetails($note, Details::QUOTE_STATE);
	}

	/** A property that is an id, or an object or Link carrying one. */
	private static function idOf(mixed $value): string {
		if (is_array($value)) {
			$value = $value['id'] ?? $value['href'] ?? '';
		}

		return is_string($value) ? $value : '';
	}

	private static function sameHost(string $a, string $b): bool {
		$hostA = strtolower((string)parse_url($a, PHP_URL_HOST));

		return $hostA !== '' && $hostA === strtolower((string)parse_url($b, PHP_URL_HOST));
	}
}
