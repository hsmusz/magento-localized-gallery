<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Test\Unit\Plugin;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Gallery\DeleteValidator;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MoveCloser\LocalizedMedia\Plugin\AllowManagedImageRemoval;
use PHPUnit\Framework\TestCase;

class AllowManagedImageRemovalTest extends TestCase
{
    private const ERRORS = ['The image cannot be removed as it has been assigned to the other image role'];

    public function testMarkedImageIsRemovable(): void
    {
        self::assertSame([], $this->validate('64835'));
    }

    public function testUnmarkedImageKeepsTheRoleError(): void
    {
        self::assertSame(self::ERRORS, $this->validate(false));
    }

    private function validate(string|false $markedValueId): array
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn($markedValueId);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getId')->willReturn(306);

        return (new AllowManagedImageRemoval($resource))->afterValidate(
            $this->createMock(DeleteValidator::class),
            self::ERRORS,
            $product,
            '/e/9/en.png'
        );
    }
}
