<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CardDAV\Import;

use OCA\DAV\CardDAV\AddressBookImpl;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\DAV\CardDAV\Import\ImportCountEvent;
use OCA\DAV\CardDAV\Import\ImportDisposition;
use OCA\DAV\CardDAV\Import\ImportObjectEvent;
use OCA\DAV\CardDAV\Import\ImportService;
use OCP\Contacts\ContactsImportOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;

class ImportServiceTest extends \Test\TestCase {

	private ImportService $service;
	private AddressBookImpl|MockObject $addressBook;
	private CardDavBackend|MockObject $backend;

	protected function setUp(): void {
		parent::setUp();

		$this->backend = $this->createMock(CardDavBackend::class);
		$this->service = new ImportService($this->backend);
		$this->addressBook = $this->createMock(AddressBookImpl::class);
	}

	public static function validationProvider(): array {
		return [
			'default validation' => [ContactsImportOptions::VALIDATE_SKIP],
			'no validation' => [ContactsImportOptions::VALIDATE_NONE],
			'strict validation' => [ContactsImportOptions::VALIDATE_FAIL],
		];
	}

	#[DataProvider('validationProvider')]
	public function testImportWithoutUID(int $validation): void {
		$cardsToImport = [
			new VCard(['VERSION' => '3.0', 'FN' => 'Erika Mustermann', 'N' => 'Mustermann;Erika;;;'], false),
			new VCard(['VERSION' => '3.0', 'UID' => 'existing-uid', 'FN' => 'Existing Contact', 'N' => 'Contact;Existing;;;'], false),
			new VCard(['VERSION' => '3.0', 'FN' => 'Max Mustermann', 'N' => 'Mustermann;Max;;;'], false),
		];
		$options = new ContactsImportOptions();
		$options->setCounts(true);
		$options->setValidate($validation);

		$this->addressBook->expects($this->once())
			->method('getKey')
			->willReturn('1');

		$lookedUpUIDs = [];
		$this->backend->expects($this->exactly(3))
			->method('getCardByUID')
			->willReturnCallback(function (int $addressBookId, string $uid) use (&$lookedUpUIDs): ?array {
				$this->assertSame(1, $addressBookId);
				$this->assertNotSame('', $uid);
				$lookedUpUIDs[] = $uid;
				return null;
			});

		$cards = [];
		$this->backend->expects($this->exactly(3))
			->method('createCard')
			->willReturnCallback(function (int $addressBookId, string $uri, string $data) use (&$cards): string {
				$this->assertSame(1, $addressBookId);
				$cards[] = Reader::read($data);
				return 'etag';
			});
		$this->backend->expects($this->never())->method('updateCard');

		$generator = static function () use ($cardsToImport): \Generator {
			yield 'counts' => ['VCARD' => count($cardsToImport)];
			yield from $cardsToImport;
		};
		$result = iterator_to_array($this->service->importProcess(null, $this->addressBook, $options, $generator), false);

		$this->assertCount(4, $result);
		$this->assertInstanceOf(ImportCountEvent::class, $result[0]);
		$this->assertSame(3, $result[0]->vcard);
		$this->assertCount(3, array_unique($lookedUpUIDs));
		$this->assertSame('existing-uid', $lookedUpUIDs[1]);
		$this->assertSame(['Erika Mustermann', 'Existing Contact', 'Max Mustermann'], array_map(fn ($card) => (string)$card->FN, $cards));
		foreach ($cards as $index => $card) {
			$this->assertSame($lookedUpUIDs[$index], (string)$card->UID);
			$event = $result[$index + 1];
			$this->assertInstanceOf(ImportObjectEvent::class, $event);
			$this->assertSame($lookedUpUIDs[$index], $event->identifier);
			$this->assertSame(ImportDisposition::Created, $event->disposition);
		}
	}

	public function testImportTextWithoutUID(): void {
		// cards without a UID surround a card with a numeric UID that PHP casts to an integer array key
		$stream = fopen('php://memory', 'r+');
		fwrite($stream,
			"BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Erika Mustermann\r\nN:Mustermann;Erika;;;\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:0\r\nFN:Numeric Contact\r\nN:Contact;Numeric;;;\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Max Mustermann\r\nN:Mustermann;Max;;;\r\nEND:VCARD\r\n"
		);
		rewind($stream);
		$options = new ContactsImportOptions();
		$options->setCounts(true);

		$this->addressBook->method('getKey')->willReturn('1');
		$this->backend->method('getCardByUID')->willReturn(null);

		$cards = [];
		$this->backend->expects($this->exactly(3))
			->method('createCard')
			->willReturnCallback(function (int $addressBookId, string $uri, string $data) use (&$cards): string {
				$cards[] = Reader::read($data);
				return 'etag';
			});

		$result = iterator_to_array($this->service->import($stream, $this->addressBook, $options), false);

		$this->assertCount(4, $result);
		$this->assertInstanceOf(ImportCountEvent::class, $result[0]);
		$this->assertSame(3, $result[0]->vcard);
		$this->assertSame(['Erika Mustermann', 'Numeric Contact', 'Max Mustermann'], array_map(fn ($card) => (string)$card->FN, $cards));
		$this->assertSame('0', (string)$cards[1]->UID);
		$this->assertCount(3, array_unique(array_map(fn ($card) => (string)$card->UID, $cards)));
		foreach (array_slice($result, 1) as $event) {
			$this->assertInstanceOf(ImportObjectEvent::class, $event);
			$this->assertSame(ImportDisposition::Created, $event->disposition);
		}
	}

	public static function parseErrorProvider(): array {
		return [
			'continue' => [ContactsImportOptions::ERROR_CONTINUE, 2],
			'fail' => [ContactsImportOptions::ERROR_FAIL, 1],
		];
	}

	#[DataProvider('parseErrorProvider')]
	public function testImportReportsMalformedCard(int $policy, int $created): void {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream,
			"BEGIN:VCARD\r\nVERSION:3.0\r\nUID:first\r\nFN:First\r\nN:First;;;;\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:broken\r\nINVALID LINE\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:last\r\nFN:Last\r\nN:Last;;;;\r\nEND:VCARD\r\n"
		);
		rewind($stream);
		$options = new ContactsImportOptions();
		$options->setCounts(true);
		$options->setErrors($policy);
		$this->addressBook->method('getKey')->willReturn('1');
		$this->backend->expects($this->exactly($created))->method('getCardByUID')->willReturn(null);
		$this->backend->expects($this->exactly($created))->method('createCard')->willReturn('etag');
		$result = iterator_to_array($this->service->import($stream, $this->addressBook, $options), false);

		$this->assertCount($created + 2, $result);
		$this->assertSame(3, $result[0]->vcard);
		$this->assertSame(ImportDisposition::Created, $result[1]->disposition);
		$this->assertSame(ImportDisposition::Error, $result[2]->disposition);
		$this->assertStringContainsString('vCard at byte', $result[2]->errors[0]);
		if ($policy === ContactsImportOptions::ERROR_CONTINUE) {
			$this->assertSame(ImportDisposition::Created, $result[3]->disposition);
			$this->assertSame('last', $result[3]->identifier);
		}
	}


	public function testImportLegacyVCardPreservesLabelsAndQuotedPrintable(): void {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream,
			"BEGIN:VCARD\r\nVERSION:2.1\r\nN:Test;;;;\r\nFN;CHARSET=UTF-8;ENCODING=QUOTED-PRINTABLE:=41=42=\r\n=43=44\r\n"
			. "TEL;X-Example, Label;PREF:123\r\nTEL;X-Büro:456\r\nEMAIL;X-Example Label:test@example.invalid\r\nUID:keep-me\r\nEND:VCARD\r\n"
		);
		rewind($stream);
		$cards = iterator_to_array($this->service->importText($stream), false);
		$this->assertCount(1, $cards);
		$card = Reader::read($cards[0]->serialize());
		$this->assertSame('3.0', (string)$card->VERSION);
		$this->assertSame('ABCD', (string)$card->FN);
		$this->assertSame('keep-me', (string)$card->UID);
		$tels = $card->select('TEL');
		$this->assertContains('X-Example, Label', $tels[0]['TYPE']->getParts());
		$this->assertContains('PREF', $tels[0]['TYPE']->getParts());
		$this->assertContains('X-Büro', $tels[1]['TYPE']->getParts());
		$this->assertContains('X-Example Label', $card->EMAIL['TYPE']->getParts());
	}

	public function testImportLegacyVCardWithMissingNameAndEmptyCard(): void {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream,
			"BEGIN:VCARD\r\nVERSION:2.1\r\nTEL:123\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:2.1\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:modern\r\nFN:Modern\r\nEND:VCARD\r\n"
		);
		rewind($stream);
		$cards = iterator_to_array($this->service->importText($stream), false);
		$this->assertCount(3, $cards);
		$this->assertSame('123', (string)$cards[0]->FN);
		$this->assertTrue(isset($cards[0]->N));
		$this->assertInstanceOf(ImportObjectEvent::class, $cards[1]);
		$this->assertSame(ImportDisposition::Error, $cards[1]->disposition);
		$this->assertSame('4.0', (string)$cards[2]->VERSION);
		$this->assertSame('modern', (string)$cards[2]->UID);
	}


	public static function legacyValidationPolicyProvider(): array {
		return [
			'skip' => [ContactsImportOptions::VALIDATE_SKIP, 2],
			'fail' => [ContactsImportOptions::VALIDATE_FAIL, 1],
		];
	}

	#[DataProvider('legacyValidationPolicyProvider')]
	public function testImportLegacyEmptyCardValidationPolicy(int $policy, int $created): void {
		$stream = fopen('php://memory', 'r+');
		fwrite($stream,
			"BEGIN:VCARD\r\nVERSION:2.1\r\nTEL:123\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:2.1\r\nEND:VCARD\r\n"
			. "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:modern\r\nFN:Modern\r\nEND:VCARD\r\n"
		);
		rewind($stream);
		$options = new ContactsImportOptions();
		$options->setValidate($policy);
		$options->setErrors(ContactsImportOptions::ERROR_FAIL);
		$this->addressBook->method('getKey')->willReturn('1');
		$this->backend->expects($this->exactly($created))->method('getCardByUID')->willReturn(null);
		$this->backend->expects($this->exactly($created))->method('createCard')->willReturn('etag');
		$result = iterator_to_array($this->service->import($stream, $this->addressBook, $options), false);

		$this->assertCount($created + 1, $result);
		$this->assertSame(ImportDisposition::Created, $result[0]->disposition);
		$this->assertSame(ImportDisposition::Error, $result[1]->disposition);
		$this->assertStringContainsString('Empty vCard', $result[1]->errors[0]);
		if ($policy === ContactsImportOptions::VALIDATE_SKIP) {
			$this->assertSame(ImportDisposition::Created, $result[2]->disposition);
		}
	}

}
