<?php
declare(strict_types=1);

namespace KramKit\ProductGrid\Test\Unit;

use KramKit\ProductGrid\Model\Access;
use KramKit\ProductGrid\Model\Drafts;
use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class DraftsTest extends TestCase
{
    /** @var Drafts */
    private Drafts $drafts;
    /** @var int */
    private int $actor = 4;
    /** @var array */
    private array $data = [];

    protected function setUp(): void
    {
        $session = $this->createStub(Session::class);
        $session->method('getData')->willReturnCallback(fn (string $key) => $this->data[$key] ?? null);
        $session->method('__call')->willReturnCallback(function (string $method, array $arguments): void {
            self::assertSame('setData', $method);
            [$key, $value] = $arguments;
            $this->data[$key] = $value;
        });
        $access = $this->createStub(Access::class);
        $access->method('actor')->willReturnCallback(fn () => $this->actor);
        $this->drafts = new Drafts($session, $access);
    }

    public function testReplacedReviewIsInvalid(): void
    {
        $token = $this->drafts->open([1]);
        $review = $this->drafts->review($token, ['first']);
        $this->drafts->review($token, ['second']);
        $this->expectException(LocalizedException::class);
        $this->drafts->consume($token, $review);
    }

    public function testCanOnlyConsumeOnce(): void
    {
        $token = $this->drafts->open([1]);
        $review = $this->drafts->review($token, ['first']);
        self::assertSame(['first'], $this->drafts->consume($token, $review));
        $this->expectException(LocalizedException::class);
        $this->drafts->consume($token, $review);
    }

    public function testActorChangeInvalidatesDraft(): void
    {
        $token = $this->drafts->open([1]);
        $this->actor = 5;
        $this->expectException(LocalizedException::class);
        $this->drafts->rows($token);
    }

    public function testOnlyFourMostRecentSelectionsRemain(): void
    {
        $first = $this->drafts->open([1]);
        for ($i = 2; $i <= 5; $i++) {
            $last = $this->drafts->open([$i]);
        }
        self::assertSame([5], $this->drafts->rows($last));
        $this->expectException(LocalizedException::class);
        $this->drafts->rows($first);
    }

    public function testExpiredDraftIsRejected(): void
    {
        $token = $this->drafts->open([1]);
        $this->data[array_key_first($this->data)][$token]['expires'] = time() - 1;
        $this->expectException(LocalizedException::class);
        $this->drafts->rows($token);
    }
}
