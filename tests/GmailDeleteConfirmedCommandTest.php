<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{EmailPreparationService, GmailDraftGatewayInterface, GmailDraftService};
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class GmailDeleteConfirmedCommandTest extends KernelTestCase
{
    public function testConfirmedDeletionCommandRequiresYesAndThePreviewMessageId(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $gateway = $this->createMock(GmailDraftGatewayInterface::class);
        $gateway->method('configured')->willReturn(true);
        $calls = [];
        $gateway->expects(self::exactly(2))->method('deleteConfirmed')->willReturnCallback(static function (array $request) use (&$calls): array {
            $calls[] = $request;
            $response = ['ok'=>true, 'account'=>$request['account'], 'draft_id'=>$request['draft_id'],
                'message_id'=>'fixture-message', 'recipient'=>$request['expected_recipient']];
            return $response + (($request['confirm'] ?? false)
                ? ['state'=>'deleted_internal', 'backup_id'=>'draft-abc_.eml', 'deleted_at'=>12345, 'reused'=>false]
                : ['state'=>'preview', 'subject'=>'Security report: example.invalid']);
        });
        $container->set(GmailDraftService::class, new GmailDraftService($container->get('doctrine.dbal.default_connection'),
            $container->get(EmailPreparationService::class), $gateway, 'reporter@example.invalid'));
        $tester = new CommandTester((new Application(self::$kernel))->find('app:stages:gmail-delete-confirmed'));
        $options = ['--draft-id'=>'r-fixture', '--recipient'=>'OPS@EXAMPLE.INVALID'];
        self::assertSame(0, $tester->execute($options));
        $preview = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('preview', $preview['status']);
        self::assertSame('fixture-message', $preview['message_id']);
        self::assertSame('preview_confirmed_delete', $calls[0]['operation']);
        self::assertArrayNotHasKey('confirm', $calls[0]);
        self::assertSame('ops@example.invalid', $calls[0]['expected_recipient']);
        self::assertSame(2, $tester->execute($options + ['--yes'=>true]));
        self::assertSame('invalid_input', json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertSame(0, $tester->execute($options + ['--yes'=>true, '--message-id'=>$preview['message_id']]));
        self::assertSame('draft-abc_.eml', json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['backup_id']);
        self::assertSame('delete_confirmed', $calls[1]['operation']);
        self::assertTrue($calls[1]['confirm']);
        self::assertSame($preview['message_id'], $calls[1]['expected_message_id']);
    }
}
