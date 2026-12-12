<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\mail;

use Codeception\Test\Unit;
use Craft;
use craft\mail\Mailer;
use craft\mail\Message;
use UnitTester;

/**
 * SystemMessageLinksTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class SystemMessageLinksTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected $tester;

    /**
     * @dataProvider systemMessageKeyDataProvider
     */
    public function testDefaultMessageLinkIsEncodedOnce(string $key): void
    {
        $link = 'https://example.com/index.php?p=actions/commerce/downloads/pdf&number=abc&option=receipt';

        $mailer = new Mailer([
            'from' => ['from@example.com' => 'Store'],
            'messageClass' => Message::class,
            'useFileTransport' => true,
        ]);
        $message = $mailer->composeFromKey($key, ['link' => $link])->setTo('to@example.com');

        self::assertTrue($mailer->send($message));
        self::assertStringContainsString('href="' . str_replace('&', '&amp;', $link) . '"', $message->getSymfonyEmail()->getHtmlBody());
        self::assertStringContainsString($link, $message->getSymfonyEmail()->getTextBody());
    }

    /**
     * @return array<string, array{string}>
     */
    public function systemMessageKeyDataProvider(): array
    {
        return [
            'pdf download' => ['commerce_pdf_download'],
            'cart recovery' => ['commerce_cart_recovery'],
        ];
    }
}
