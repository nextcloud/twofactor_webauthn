<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\Db;

use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntity;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Uid\Uuid;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\CredentialRecord;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\TrustPath\CertificateTrustPath;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\TrustPath\EmptyTrustPath;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\TrustPath\TrustPath;
use PHPUnit\Framework\TestCase;

class PublicKeyCredentialEntityTest extends TestCase {
	public static function trustPaths(): array {
		return [
			'empty' => [EmptyTrustPath::create(), '[]'],
			'certificates' => [CertificateTrustPath::create(['certificate 1', 'certificate 2']), '{"x5c":["certificate 1","certificate 2"]}'],
		];
	}

	public static function storedTrustPaths(): array {
		return [
			...self::trustPaths(),
			'certificates with original class name' => [
				CertificateTrustPath::create(['certificate 1', 'certificate 2']),
				'{"type":"Webauthn\\\\TrustPath\\\\CertificateTrustPath","x5c":["certificate 1","certificate 2"]}',
			],
		];
	}

	/**
	 * @dataProvider trustPaths
	 */
	public function testStoresTrustPathWithoutClassName(TrustPath $trustPath, string $stored): void {
		$credentialRecord = $this->createCredentialRecord($trustPath);

		$entity = PublicKeyCredentialEntity::fromCredentialRecord('key', $credentialRecord, 1700000000);

		self::assertSame($stored, $entity->getTrustPath());
	}

	/**
	 * @dataProvider storedTrustPaths
	 */
	public function testLoadsStoredTrustPath(TrustPath $trustPath, string $stored): void {
		$entity = PublicKeyCredentialEntity::fromCredentialRecord('key', $this->createCredentialRecord(EmptyTrustPath::create()), 1700000000);
		$entity->setTrustPath($stored);

		$credentialRecord = $entity->toCredentialRecord();

		self::assertEquals($trustPath, $credentialRecord->trustPath);
	}

	private function createCredentialRecord(TrustPath $trustPath): CredentialRecord {
		return CredentialRecord::create(
			'credential id',
			'public-key',
			['usb'],
			'none',
			$trustPath,
			Uuid::fromString('00000000-0000-0000-0000-000000000000'),
			'public key',
			'user',
			1,
		);
	}
}
