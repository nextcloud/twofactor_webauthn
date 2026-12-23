<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Tests\Unit\Db;

use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntity;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Uid\NilUuid;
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
			'empty with original class name' => [
				EmptyTrustPath::create(),
				'{"type":"Webauthn\\\\TrustPath\\\\EmptyTrustPath"}',
			],
			'certificates with original class name' => [
				CertificateTrustPath::create(['certificate 1', 'certificate 2']),
				'{"type":"Webauthn\\\\TrustPath\\\\CertificateTrustPath","x5c":["certificate 1","certificate 2"]}',
			],
			'not decodable' => [EmptyTrustPath::create(), ''],
		];
	}

	/**
	 * @dataProvider trustPaths
	 */
	public function testStoresTrustPathWithoutClassName(TrustPath $trustPath, string $stored): void {
		$source = $this->createSource($trustPath);

		$entity = PublicKeyCredentialEntity::fromPublicKeyCrendentialSource('key', $source, 1700000000);

		self::assertSame($stored, $entity->getTrustPath());
	}

	/**
	 * @dataProvider storedTrustPaths
	 */
	public function testLoadsStoredTrustPath(TrustPath $trustPath, string $stored): void {
		$entity = PublicKeyCredentialEntity::fromPublicKeyCrendentialSource('key', $this->createSource(EmptyTrustPath::create()), 1700000000);
		$entity->setTrustPath($stored);

		$source = $entity->toPublicKeyCredentialSource();

		self::assertEquals($trustPath, $source->trustPath);
	}

	private function createSource(TrustPath $trustPath): CredentialRecord {
		return CredentialRecord::create(
			'credential id',
			'public-key',
			['usb'],
			'none',
			$trustPath,
			new NilUuid(),
			'public key',
			'user',
			1,
		);
	}
}
