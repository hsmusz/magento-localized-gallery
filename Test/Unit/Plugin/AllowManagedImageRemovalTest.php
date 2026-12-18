<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Test\Unit\Plugin;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MoveCloser\LocalizedMedia\Plugin\AllowManagedImageRemoval;
use PHPUnit\Framework\TestCase;

class AllowManagedImageRemovalTest extends TestCase
{
    private const ERRORS = ['The image cannot be removed as it has been assigned to the other image role'];

    public function testMarkedImageHeldOnlyByManagedStoreRolesIsRemovable(): void
    {
        self::assertSame([], $this->validate(marked: '64835', unmanagedRole: false));
    }

    public function testMarkedImageHeldByDefaultScopeRoleStaysProtected(): void
    {
        self::assertSame(self::ERRORS, $this->validate(marked: '64835', unmanagedRole: '901'));
    }

    public function testUnmarkedImageStaysProtected(): void
    {
        self::assertSame(self::ERRORS, $this->validate(marked: false, unmanagedRole: false));
    }

    private function validate(string|false $marked, string|false $unmanagedRole): array
    {
        $select = $this->createMock(Select::class);
        foreach (['from', 'join', 'where', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteInto')->willReturnArgument(0);
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls($marked, $unmanagedRole);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $mediaConfig = $this->createMock(MediaConfig::class);
        $mediaConfig->method('getMediaAttributeCodes')->willReturn(['image', 'small_image', 'thumbnail', 'swatch_image']);

        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(306);
        $product->method('getStoreIds')->willReturn([4, 7]);
        $product->method('getStoreId')->willReturn(0);

        return (new AllowManagedImageRemoval($resource, $mediaConfig))->afterValidate(
            $this->createMock(DeleteValidator::class),
            self::ERRORS,
            $product,
            '/e/9/en.png'
        );
    }
}
