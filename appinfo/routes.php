<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\AppInfo;

/**
 * Every route of this app is a `#[FrontpageRoute]` on the controller method it
 * belongs to, except the one below.
 *
 * `/api/v1/accounts/{id}` accepts slashes in `{id}` — a client may hold an
 * actor URI rather than a numeric id — so it also matches
 * `/api/v1/accounts/{account}/featured_tags` and `/api/v1/accounts/{account}/lists`,
 * and has to be offered to the matcher after them. Those two live in
 * `DiscoveryController` and `ListController`, and the server walks the
 * controller directory with a `DirectoryIterator`: the order in which two
 * *different* controllers contribute their attribute routes is whatever the
 * filesystem returns, so no arrangement of attributes can put this one last.
 * `appinfo/routes.php` is loaded after every attribute route of the app, which
 * is exactly the guarantee this route needs, so it stays here.
 *
 * `/@{username}/{token}` is here for the same reason. `{token}` matches any
 * single segment, so it also matches `/@{username}/collections`, which is a
 * page of `SocialPubController` — and on an install where the directory
 * happened to hand `ActivityPubController` back first, this route was offered
 * to the matcher first and swallowed it. `resolvePost()` then found no post
 * called `collections`, and the reader got "Post not found" (#2284). A
 * signed-in reader did not: the 404 branch hands them the app, whose own
 * router then drew the page — so the bug looked like "public visitors cannot
 * see the page", and it appeared or not depending on the order a filesystem
 * returns two files in.
 *
 * `ActivityPubController::displayPost()` also has `/@{username}/{token}/replies`,
 * `/@{username}/{token}/quote_authorizations/{stamp}` and the
 * `reply_authorizations`, `like_authorizations` and `announce_authorizations`
 * of the same shape on its siblings;
 * those carry more segments and cannot match a one-segment path, so they stay
 * as attributes.
 *
 * `/api/{path}` is the client API's catch-all for a browser client of
 * another origin: the CORS preflight (`OPTIONS`) of any of its addresses and,
 * for every other verb, a 404 that carries the CORS headers, so the client
 * reads that an endpoint is missing instead of seeing a network error. They
 * come after every route of the app, so they only answer what no route takes.
 * They leave out the three addresses whose route ends in a slash, written
 * without it (`$trailingSlashRoutes`): the server matches the address as
 * sent and tries again with a slash only when no route matched its path at
 * all, whatever the verb, so a catch-all matching `/api/v1/timelines/public`
 * would have kept that retry from reaching `/api/v1/timelines/{timeline}/`.
 * `ClientApiCorsTest` walks every client-API route against the server's
 * router to keep the list right.
 *
 * Routes that only have to beat routes of their own controller need nothing
 * special: within one class the attributes are read in method-declaration
 * order.
 *
 * `RootRoutes` declares what apps and other servers ask for at the root of the
 * domain a second time, for a Nextcloud that lets this app answer there.
 */
// the timelines with a route of their own are reached without the retry
$trailingSlashRoutes = ['v1/favourites', 'v1/instance', 'v1/timelines/(?!bluesky$|interests$|link$)[^/]+'];
$unmatched = ['path' => '(?!(?:' . implode('|', $trailingSlashRoutes) . ')$).+'];

$declaredHere = [
	['name' => 'AccountApi#accountGet', 'url' => '/api/v1/accounts/{id}', 'verb' => 'GET', 'requirements' => ['id' => '.+']],
	['name' => 'ActivityPub#displayPost', 'url' => '/@{username}/{token}', 'verb' => 'GET'],
	['name' => 'ClientApiPreflight#preflight', 'url' => '/api/{path}', 'verb' => 'OPTIONS', 'requirements' => $unmatched],
	['name' => 'ClientApiPreflight#notFound', 'url' => '/api/{path}', 'verb' => 'GET', 'requirements' => $unmatched, 'postfix' => 'get'],
	['name' => 'ClientApiPreflight#notFound', 'url' => '/api/{path}', 'verb' => 'POST', 'requirements' => $unmatched, 'postfix' => 'post'],
	['name' => 'ClientApiPreflight#notFound', 'url' => '/api/{path}', 'verb' => 'PUT', 'requirements' => $unmatched, 'postfix' => 'put'],
	['name' => 'ClientApiPreflight#notFound', 'url' => '/api/{path}', 'verb' => 'PATCH', 'requirements' => $unmatched, 'postfix' => 'patch'],
	['name' => 'ClientApiPreflight#notFound', 'url' => '/api/{path}', 'verb' => 'DELETE', 'requirements' => $unmatched, 'postfix' => 'delete'],
];

return ['routes' => array_merge($declaredHere, RootRoutes::for(RootRoutes::requestedPath(), $declaredHere))];
