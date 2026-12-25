<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Service;

use Exception;
use OCA\TwoFactorWebauthn\AuditLog\Operation;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntity;
use OCA\TwoFactorWebauthn\Db\PublicKeyCredentialEntityMapper;
use OCA\TwoFactorWebauthn\Event\StateChanged;
use OCA\TwoFactorWebauthn\Model\Device;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Manager;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Signature\ECDSA;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Signature\EdDSA;
use OCA\TwoFactorWebauthn\Vendor\Cose\Algorithm\Signature\RSA;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use OCA\TwoFactorWebauthn\Vendor\Symfony\Component\Serializer\SerializerInterface;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\AndroidKeyAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\AttestationStatementSupportManager;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\FidoU2FAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AttestationStatement\TPMAttestationStatementSupport;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticationExtensions\AuthenticationExtension;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAssertionResponse;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAssertionResponseValidator;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAttestationResponse;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorAttestationResponseValidator;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\AuthenticatorSelectionCriteria;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\Denormalizer\WebauthnSerializerFactory;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredential;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialCreationOptions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialDescriptor;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialOptions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialParameters;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialRequestOptions;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialRpEntity;
use OCA\TwoFactorWebauthn\Vendor\Webauthn\PublicKeyCredentialUserEntity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUser;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use Throwable;

class WebAuthnManager {
	public const TWOFACTORAUTH_WEBAUTHN_REGISTRATION = 'twofactorauth_webauthn_regs';
	public const TWOFACTORAUTH_WEBAUTHN_REQUEST = 'twofactorauth_webauthn_request';
	private const U2F_PUBLIC_KEY_PREFIX = "\x04";
	/**
	 * @var ISession
	 */
	private $session;
	/**
	 * @var PublicKeyCredentialEntityMapper
	 */
	private $mapper;
	/**
	 * @var IEventDispatcher
	 */
	private $eventDispatcher;

	/** @var LoggerInterface */
	private $logger;

	public function __construct(
		ISession $session,
		PublicKeyCredentialEntityMapper $mapper,
		IEventDispatcher $eventDispatcher,
		LoggerInterface $logger,
		private readonly IRequest $request,
		private readonly ISecureRandom $random,
		private readonly ITimeFactory $time,
	) {
		$this->session = $session;
		$this->mapper = $mapper;
		$this->eventDispatcher = $eventDispatcher;
		$this->logger = $logger;
	}

	/**
	 * @return array<string, mixed> the options for navigator.credentials.create() in their JSON form
	 */
	public function startRegistration(IUser $user, string $serverHost): array {
		$rpEntity = new PublicKeyCredentialRpEntity(
			'Nextcloud',
			$this->stripPort($serverHost),
			null,
		);

		$userEntity = new PublicKeyCredentialUserEntity(
			$user->getUID(),
			$user->getUID(),
			$user->getDisplayName(),
			null,
		);

		$challenge = $this->random->generate(32);

		$timeout = 60000;

		$publicKeyCredentialParametersList = array_map(
			PublicKeyCredentialParameters::createPk(...),
			iterator_to_array($this->buildAlgorithmManager()->list()),
		);

		$excludedPublicKeyDescriptors = [
		];

		$authenticatorSelectionCriteria = new AuthenticatorSelectionCriteria(
			AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_NO_PREFERENCE,
			AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
			AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_NO_PREFERENCE,
		);

		$publicKeyCredentialCreationOptions = new PublicKeyCredentialCreationOptions(
			$rpEntity,
			$userEntity,
			$challenge,
			$publicKeyCredentialParametersList,
			$authenticatorSelectionCriteria,
			PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
			$excludedPublicKeyDescriptors,
			$timeout,
		);

		return $this->storeOptions(self::TWOFACTORAUTH_WEBAUTHN_REGISTRATION, $publicKeyCredentialCreationOptions);
	}

	/**
	 * The algorithms offered for new devices, in order of preference, and accepted at sign-in
	 */
	private function buildAlgorithmManager(): Manager {
		$coseAlgorithmManager = new Manager();
		$coseAlgorithmManager->add(new ECDSA\ES256());
		// Needs the sodium extension, which is optional for Nextcloud
		if (EdDSA\EdDSA::isSupported()) {
			$coseAlgorithmManager->add(new EdDSA\EdDSA());
		}
		$coseAlgorithmManager->add(new RSA\RS256());

		return $coseAlgorithmManager;
	}

	private function buildAttestationStatementSupportManager(): AttestationStatementSupportManager {
		// Attestation Statement Support Manager
		$attestationStatementSupportManager = new AttestationStatementSupportManager();
		$attestationStatementSupportManager->add(new NoneAttestationStatementSupport());
		$attestationStatementSupportManager->add(new FidoU2FAttestationStatementSupport());
		$attestationStatementSupportManager->add(new AndroidKeyAttestationStatementSupport());
		// Some TPMs still sign their attestation with SHA-1
		$attestationStatementSupportManager->add(new TPMAttestationStatementSupport(acknowledgeInsecureAlgorithm: true));
		$attestationStatementSupportManager->add(new PackedAttestationStatementSupport($this->buildAlgorithmManager()));

		return $attestationStatementSupportManager;
	}

	/**
	 * @param AttestationStatementSupportManager $attestationStatementSupportManager the attestation formats to read, only needed for registration responses
	 */
	private function buildSerializer(AttestationStatementSupportManager $attestationStatementSupportManager): SerializerInterface {
		return (new WebauthnSerializerFactory($attestationStatementSupportManager))->create();
	}

	/**
	 * Keeps the options in the session for the second step of the ceremony
	 *
	 * @return array<string, mixed> the options as decoded JSON
	 */
	private function storeOptions(string $key, PublicKeyCredentialOptions $options): array {
		$json = $this->buildSerializer(new AttestationStatementSupportManager())->serialize(
			$options,
			'json',
			[AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
		);
		/** @var array<string, mixed> $jsonOptions */
		$jsonOptions = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		$this->session->set($key, $jsonOptions);

		return $jsonOptions;
	}

	/**
	 * @template T of PublicKeyCredentialOptions
	 * @param class-string<T> $class
	 * @return T
	 */
	private function loadOptions(SerializerInterface $serializer, string $key, string $class): PublicKeyCredentialOptions {
		return $serializer->deserialize(json_encode($this->session->get($key), JSON_THROW_ON_ERROR), $class, 'json');
	}

	public function finishRegister(IUser $user, string $name, $data): Device {
		if (!$this->session->exists(self::TWOFACTORAUTH_WEBAUTHN_REGISTRATION)) {
			throw new Exception('Twofactor Webauthn registration process was not properly initialized');
		}

		$attestationStatementSupportManager = $this->buildAttestationStatementSupportManager();
		$serializer = $this->buildSerializer($attestationStatementSupportManager);

		// Retrieve the PublicKeyCredentialCreationOptions object created earlier
		$publicKeyCredentialCreationOptions = $this->loadOptions($serializer, self::TWOFACTORAUTH_WEBAUTHN_REGISTRATION, PublicKeyCredentialCreationOptions::class);

		$ceremonyStepManagerFactory = new CeremonyStepManagerFactory();
		$ceremonyStepManagerFactory->setAttestationStatementSupportManager($attestationStatementSupportManager);

		// Authenticator Attestation Response Validator
		$authenticatorAttestationResponseValidator = new AuthenticatorAttestationResponseValidator(
			$ceremonyStepManagerFactory->creationCeremony(),
		);

		// Load the data
		$publicKeyCredential = $serializer->deserialize($data, PublicKeyCredential::class, 'json');
		$response = $publicKeyCredential->response;

		// Check if the response is an Authenticator Attestation Response
		if (!$response instanceof AuthenticatorAttestationResponse) {
			throw new \RuntimeException('Not an authenticator attestation response');
		}

		// Check the response against the request
		$publicKeyCredentialSource = $authenticatorAttestationResponseValidator->check(
			$response,
			$publicKeyCredentialCreationOptions,
			$this->stripPort($this->request->getServerHost()),
		);

		$entity = PublicKeyCredentialEntity::fromPublicKeyCrendentialSource(
			$name,
			$publicKeyCredentialSource,
			$this->time->getTime(),
		);
		$entity = $this->mapper->insert($entity);
		$this->eventDispatcher->dispatch(StateChanged::class, new StateChanged($user, true));
		$this->eventDispatcher->dispatchTyped(Operation::DeviceRegistered->event('Two-factor WebAuthn device %s was registered for user %s', [
			'deviceId' => $entity->getId(),
			'userId' => $user->getUID(),
		]));
		return Device::fromPublicKeyCredentialEntity($entity);
	}

	/**
	 * @param IUser $user
	 * @return Device[]
	 */
	public function getDevices(IUser $user): array {
		$credentials = $this->mapper->findPublicKeyCredentials($user->getUID());
		return array_map(Device::fromPublicKeyCredentialEntity(...), $credentials);
	}

	private function stripPort(string $serverHost): string {
		/** @var ?string $serverHostWithoutPort */
		$serverHostWithoutPort = preg_replace('/(:\d+$)/', '', $serverHost);
		if ($serverHostWithoutPort === null) {
			throw new \RuntimeException("Failed to strip port from server host: preg_replace returned null (serverHost=$serverHost)");
		}

		return $serverHostWithoutPort;
	}

	/**
	 * @return list<PublicKeyCredentialEntity>
	 */
	private function getActiveCredentials(string $uid): array {
		return array_values(array_filter(
			$this->mapper->findPublicKeyCredentials($uid),
			fn (PublicKeyCredentialEntity $credential) => $credential->isActive() === true,
		));
	}

	/**
	 * @param list<PublicKeyCredentialEntity> $credentials
	 * @return list<PublicKeyCredentialDescriptor>
	 */
	private function toCredentialDescriptors(array $credentials): array {
		return array_map(
			fn (PublicKeyCredentialEntity $credential) => $credential->toPublicKeyCredentialSource()->getPublicKeyCredentialDescriptor(),
			$credentials,
		);
	}

	/**
	 * Credentials migrated from twofactor_u2f (see U2FMigrator) are scoped to
	 * the legacy U2F AppID. Their public key is stored in the raw U2F format,
	 * other keys are CBOR maps, which never start with the U2F prefix.
	 *
	 * @param list<PublicKeyCredentialEntity> $credentials
	 */
	private function hasMigratedU2FCredential(array $credentials): bool {
		foreach ($credentials as $credential) {
			if (str_starts_with(base64_decode($credential->getCredentialPublicKey()), self::U2F_PUBLIC_KEY_PREFIX)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string, mixed> the options for navigator.credentials.get() in their JSON form
	 */
	public function startAuthenticate(IUser $user, string $serverHost): array {
		$activeCredentials = $this->getActiveCredentials($user->getUID());

		// Only request the legacy U2F AppID extension when it is actually
		// needed. Sending it unconditionally makes some platforms (e.g. Safari
		// on macOS) obtain a PIN/UV token for the wrong RP ID, so security keys
		// reject the correct PIN.
		$extensions = [];
		if ($this->hasMigratedU2FCredential($activeCredentials)) {
			$extensions[] = new AuthenticationExtension('appid', "https://$serverHost");
		}

		$publicKeyCredentialRequestOptions = new PublicKeyCredentialRequestOptions(
			$this->random->generate(32),
			$this->stripPort($serverHost),
			$this->toCredentialDescriptors($activeCredentials),
			// With "discouraged", Safari (macOS/iOS) fails the PIN exchange with
			// security keys that enforce user verification ("alwaysUv"), so the key
			// rejects the correct PIN. "preferred" works there and is what other
			// relying parties use.
			PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
			60000,
			$extensions,
		);

		return $this->storeOptions(self::TWOFACTORAUTH_WEBAUTHN_REQUEST, $publicKeyCredentialRequestOptions);
	}

	public function finishAuthenticate(IUser $user, string $data) {
		if (!$this->session->exists(self::TWOFACTORAUTH_WEBAUTHN_REQUEST)) {
			throw new Exception('Twofactor Webauthn request process was not properly initialized');
		}

		$serializer = $this->buildSerializer(new AttestationStatementSupportManager());

		// Retrieve the Options passed to the device
		$publicKeyCredentialRequestOptions = $this->loadOptions($serializer, self::TWOFACTORAUTH_WEBAUTHN_REQUEST, PublicKeyCredentialRequestOptions::class);
		// Update in case some devices where deactivated in-between
		$publicKeyCredentialRequestOptions->allowCredentials = $this->toCredentialDescriptors($this->getActiveCredentials($user->getUID()));

		$ceremonyStepManagerFactory = new CeremonyStepManagerFactory();
		$ceremonyStepManagerFactory->setAlgorithmManager($this->buildAlgorithmManager());

		// Authenticator Assertion Response Validator
		$authenticatorAssertionResponseValidator = new AuthenticatorAssertionResponseValidator(
			$ceremonyStepManagerFactory->requestCeremony(),
		);

		try {

			// Load the data
			$publicKeyCredential = $serializer->deserialize($data, PublicKeyCredential::class, 'json');
			$response = $publicKeyCredential->response;

			// Check if the response is an Authenticator Assertion Response
			if (!$response instanceof AuthenticatorAssertionResponse) {
				throw new \RuntimeException('Not an authenticator assertion response');
			}

			$entity = $this->mapper->findPublicKeyCredential(base64_encode($publicKeyCredential->rawId), $user->getUID());
			if ($entity === null) {
				throw new \RuntimeException('Unknown credential');
			}

			// Check the response against the attestation request
			$credentialRecord = $authenticatorAssertionResponseValidator->check(
				$entity->toPublicKeyCredentialSource(),
				$response,
				$publicKeyCredentialRequestOptions,
				$this->stripPort($this->request->getServerHost()),
				$user->getUID() // User handle
			);

			$entity->setCounter($credentialRecord->counter);
			$this->mapper->update($entity);

			return true;
		} catch (Throwable $e) {
			$this->logger->error('Could not verify WebAuthn: ' . $e->getMessage(), [
				'exception' => $e,
			]);

			return false;
		}
	}

	public function removeDevice(IUser $user, int $id) {
		$credential = $this->mapper->findById($id, $user->getUID());

		$this->mapper->delete($credential);

		$this->eventDispatcher->dispatchTyped(new StateChanged($user, false));
		$this->eventDispatcher->dispatchTyped(Operation::DeviceRemoved->event('Two-factor WebAuthn device %s was removed for user %s', [
			'deviceId' => $id,
			'userId' => $user->getUID(),
		]));
	}

	public function deactivateAllDevices(IUser $user) {
		foreach ($this->mapper->findPublicKeyCredentials($user->getUID()) as $credential) {
			$credential->setActive(false);
			$this->mapper->update($credential);
		}

		$this->eventDispatcher->dispatchTyped(new StateChanged($user, false, true));
		$this->eventDispatcher->dispatchTyped(Operation::ProviderDisabled->event('Two-factor WebAuthn was disabled by an admin for user %s', [
			'userId' => $user->getUID(),
		]));
	}

	public function changeActivationState(IUser $user, int $id, bool $active) {
		$credential = $this->mapper->findById($id, $user->getUID());

		$credential->setActive($active);

		$this->mapper->update($credential);

		$this->eventDispatcher->dispatchTyped(new StateChanged($user, $active));
		$this->eventDispatcher->dispatchTyped(Operation::DeviceStateChanged->event('Two-factor WebAuthn device %s of user %s was set to active: %s', [
			'deviceId' => $id,
			'userId' => $user->getUID(),
			'active' => $active ? 'yes' : 'no',
		]));
	}
}
