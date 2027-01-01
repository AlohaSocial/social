<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\AdvancedSettingsController;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\AdvancedSettings;
use OCA\Social\Service\StarterPackSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class AdvancedSettingsControllerTest extends TestCase {
	public function testARefusalNamesTheFieldAndWhatIsSavedIsAnswered(): void {
		$refusal = new SettingRefusedException('no', 'setting-out-of-range', null, ['field' => 'follow_limit', 'min' => 0, 'max' => 9]);
		$settings = $this->createStub(AdvancedSettings::class);
		$settings->method('save')->willReturnCallback(static fn (array $values): array => $values === [] ? ['a' => []] : throw $refusal);
		$packs = $this->createStub(StarterPackSettings::class);
		$packs->method('save')->willReturnCallback(static fn (bool $offered): array => $offered ? ['offered' => true] : throw $refusal);
		$controller = new AdvancedSettingsController($this->createStub(IRequest::class), $settings, $packs);

		$this->assertSame(['settings' => ['a' => []]], $controller->save()->getData());
		$this->assertSame(['offered' => true], $controller->saveStarterPacks()->getData());
		foreach ([$controller->save(['follow_limit' => 10]), $controller->saveStarterPacks(false)] as $response) {
			$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
			$this->assertSame('follow_limit', $response->getData()['field']);
		}
	}

	/** Nextcloud lets only administrators in where nothing says otherwise. */
	public function testNothingRelaxesWhoMayCallIt(): void {
		foreach ((new ReflectionClass(AdvancedSettingsController::class))->getMethods() as $method) {
			if ($method->class !== AdvancedSettingsController::class || $method->isConstructor()) {
				continue;
			}
			$attributes = array_map(static fn ($attribute): string => $attribute->getName(), $method->getAttributes());
			$this->assertSame([FrontpageRoute::class], $attributes, $method->getName());
		}
	}
}
