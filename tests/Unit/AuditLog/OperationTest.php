<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\AuditLog;

use OCA\TwoFactorWebauthn\AuditLog\Operation;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class OperationTest extends TestCase {

	private function assertOperation(Operation $operation, CriticalActionPerformedEvent $event): void {
		if (method_exists($event, 'getOperation')) {
			self::assertSame($operation->value, $event->getOperation());
		}
	}

	public static function operationProvider(): array {
		return array_map(static fn (Operation $operation): array => [$operation], Operation::cases());
	}

	/**
	 * @dataProvider operationProvider
	 */
	public function testOperationIdMatchesServerFormat(Operation $operation): void {
		self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::DeviceRemoved->event('Two-factor WebAuthn device %s was removed for user %s', ['deviceId' => 42, 'userId' => 'alice']);

		self::assertSame('Two-factor WebAuthn device %s was removed for user %s', $event->getLogMessage());
		self::assertSame(['deviceId' => 42, 'userId' => 'alice'], $event->getParameters());
		self::assertFalse($event->getObfuscateParameters());
		$this->assertOperation(Operation::DeviceRemoved, $event);
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::DeviceRegistered->event('%s %s', ['deviceId' => null, 'userId' => 'alice']);

		self::assertSame(['deviceId' => '', 'userId' => 'alice'], $event->getParameters());
	}
}
