<?php

/*
 * This file is part of the Austral Http Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\HttpBundle\Tests\Listener;

use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\DependencyInjection\Configuration;
use Austral\HttpBundle\Listener\HttpListener;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\ToolsBundle\Services\Debug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Only a JSON object sent with Content-Type: application/json is copied in the request parameters; any other JSON
 * body (string, number, boolean, null, list) or an invalid JSON body leaves the request unchanged, without error.
 */
final class HttpListenerJsonBodyTest extends TestCase
{
  /**
   * @var HttpRequest<object>
   */
  private HttpRequest $httpRequest;

  #[DataProvider('bodyThatIsNotAJsonObjectProvider')]
  public function testABodyThatIsNotAJsonObjectLeavesTheRequestUnchanged(string $body): void
  {
    $request = $this->createJsonRequest($body);

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame([], $request->request->all());
    self::assertSame($body, $request->getContent());
    self::assertSame($request, $this->httpRequest->getRequest(), 'The rest of the initialisation still runs.');
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function bodyThatIsNotAJsonObjectProvider(): iterable
  {
    yield 'string' => ['"abc"'];
    yield 'empty string' => ['""'];
    yield 'integer' => ['123'];
    yield 'float' => ['1.5'];
    yield 'zero' => ['0'];
    yield 'true' => ['true'];
    yield 'false' => ['false'];
    yield 'null' => ['null'];
    yield 'list' => ['[1,2]'];
    yield 'list of objects' => ['[{"name":"Austral"}]'];
    yield 'empty list' => ['[]'];
    yield 'empty object' => ['{}'];
    yield 'invalid JSON' => ['{"name":'];
    yield 'not JSON' => ['abc'];
    yield 'empty body' => [''];
  }

  public function testAJsonObjectIsCopiedInTheRequestParameters(): void
  {
    $request = $this->createJsonRequest('{"name":"Austral","tags":["a","b"],"options":{"enabled":true},"empty":null}');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame('Austral', $request->request->get('name'));
    self::assertSame(['a', 'b'], $request->request->all('tags'));
    self::assertSame(['enabled' => true], $request->request->all('options'));
    self::assertTrue($request->request->has('empty'));
    self::assertNull($request->request->get('empty'));
  }

  public function testAJsonObjectWithNumericKeysIsCopiedWithStringKeys(): void
  {
    $request = $this->createJsonRequest('{"1":"one","name":"Austral"}');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame(['1' => 'one', 'name' => 'Austral'], $request->request->all());
  }

  public function testAJsonObjectWithACharsetInTheContentTypeIsCopied(): void
  {
    $request = $this->createJsonRequest('{"name":"Austral"}', 'application/json; charset=utf-8');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame('Austral', $request->request->get('name'));
  }

  public function testAJsonObjectIsCopiedForASubRequest(): void
  {
    $request = $this->createJsonRequest('{"name":"Austral"}');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request, HttpKernelInterface::SUB_REQUEST));

    self::assertSame('Austral', $request->request->get('name'));
  }

  public function testAJsonBodyWithAnotherContentTypeIsIgnored(): void
  {
    $request = $this->createJsonRequest('{"name":"Austral"}', 'text/plain');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame([], $request->request->all());
  }

  public function testAJsonObjectNestedDeeperThanTheLimitOfJsonDecodeIsIgnored(): void
  {
    $request = $this->createJsonRequest('{"a":'.str_repeat('[', 600).str_repeat(']', 600).'}');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame([], $request->request->all());
  }

  /**
   * @return HttpListener<object>
   */
  private function createListener(): HttpListener
  {
    $configuration = new HttpConfiguration(new Configuration()->getConfigDefault());
    $this->httpRequest = new HttpRequest($configuration);

    return new HttpListener(
      new EventDispatcher(),
      $configuration,
      $this->httpRequest,
      $this->createMock(Debug::class)
    );
  }

  private function createJsonRequest(string $body, string $contentType = 'application/json'): Request
  {
    return Request::create('/mcp', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], $body);
  }

  private function createRequestEvent(Request $request, int $requestType = HttpKernelInterface::MAIN_REQUEST): RequestEvent
  {
    return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, $requestType);
  }
}
