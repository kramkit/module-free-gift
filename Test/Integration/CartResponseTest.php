<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Test\Integration;

use KramKit\FreeGift\Controller\Cart\Offers;
use KramKit\FreeGift\Controller\Cart\Update;
use KramKit\FreeGift\Controller\Result\CartJsonFactory;
use KramKit\FreeGift\Model\Storefront;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Http\Context;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\ObjectManagerInterface;
use Magento\PageCache\Model\App\Response\HttpPlugin;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Render actual Magento results with isolated quotes and no persisted cart changes. */
final class CartResponseTest extends TestCase
{
    private static ObjectManagerInterface $objects;

    public static function setUpBeforeClass(): void
    {
        self::$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
    }

    public function testOffersArePrivateAndStayWithTheCurrentQuote(): void
    {
        $session = $this->createStub(Session::class);
        $first = $this->createStub(Quote::class);
        $second = $this->createStub(Quote::class);
        $session->method('getQuote')->willReturn($first, $second);
        $storefront = $this->createStub(Storefront::class);
        $storefront->method('offers')->willReturnMap([[$first, [['id' => 7]]], [$second, []]]);
        $controller = new Offers($session, $storefront, self::$objects->get(CartJsonFactory::class));
        self::assertSame(['offers' => [['id' => 7]]], $this->renderPrivate($controller->execute()));
        self::assertSame(['offers' => []], $this->renderPrivate($controller->execute()));
    }

    public function testUpdatePreservesVaryOnRejectionAndSuccess(): void
    {
        $session = $this->createStub(Session::class);
        $quote = $this->createStub(Quote::class);
        $quote->method('getAllVisibleItems')->willReturn([]);
        $session->method('getQuote')->willReturn($quote);
        $request = $this->createStub(Request::class);
        $request->method('getParam')->willReturnCallback(static fn($key, $default = null) =>
            ['action' => 'reset', 'id' => 7, 'token' => 'example'][$key] ?? $default);
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willReturn(false, true);
        $storefront = $this->createMock(Storefront::class);
        $storefront->expects(self::once())->method('update')->willReturn([]);
        $controller = new Update(
            $session, $storefront, $request, $validator, self::$objects->get(CartJsonFactory::class), new NullLogger()
        );
        self::assertFalse($this->renderPrivate($controller->execute())['success']);
        self::assertTrue($this->renderPrivate($controller->execute())['success']);
    }

    public function testUnrelatedResponsesKeepNormalVaryProcessing(): void
    {
        $response = $this->response(true);
        self::$objects->get(JsonFactory::class)->create()->setData([])->renderResult($response);
        self::assertNull($response->getMetadata('NotCacheable'));
        $this->pageCache()->beforeSendResponse($response);
    }

    private function renderPrivate(Json $result): array
    {
        $response = $this->response(false);
        $response->setHeader('Cache-Control', 'public, s-maxage=600', true);
        $result->renderResult($response);
        self::assertTrue($response->getMetadata('NotCacheable'));
        $this->pageCache()->beforeSendResponse($response);
        $directives = array_map('trim', explode(',', $response->getHeader('Cache-Control')->getFieldValue()));
        self::assertEqualsCanonicalizing(['private', 'no-store', 'max-age=0'], $directives);
        self::assertSame('application/json', $response->getHeader('Content-Type')->getFieldValue());
        return json_decode($response->getContent(), true, 32, JSON_THROW_ON_ERROR);
    }

    private function response(bool $expectVary): Http
    {
        $response = $this->getMockBuilder(Http::class)->disableOriginalConstructor()
            ->onlyMethods(['headersSent', 'sendVary', 'setNoCacheHeaders'])->getMock();
        $response->method('headersSent')->willReturn(false);
        $response->expects($expectVary ? self::once() : self::never())->method('setNoCacheHeaders');
        $response->expects($expectVary ? self::once() : self::never())->method('sendVary');
        return $response;
    }

    private function pageCache(): HttpPlugin
    {
        $request = $this->createStub(Request::class);
        $request->method('get')->willReturn('existing-store-context');
        $context = $this->createStub(Context::class);
        $context->method('getVaryString')->willReturn(null);
        return new HttpPlugin($context, $request);
    }
}
