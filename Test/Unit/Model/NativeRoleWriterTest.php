<?php

declare(strict_types=1);

namespace MoveCloser\LocalizedMedia\Test\Unit\Model;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MoveCloser\LocalizedMedia\Model\MediaVisibilityProvider;
use MoveCloser\LocalizedMedia\Model\NativeRoleWriter;
use PHPUnit\Framework\TestCase;

class NativeRoleWriterTest extends TestCase
{
    private const ATTRIBUTE_IDS = ['image' => 87, 'small_image' => 88, 'thumbnail' => 89];

    /** @var array<int, array<string, string|null>> store_id => attribute code => value, null = deleted */
    private array $written = [];

    public function testFirstMarkedItemOfEachStoreGetsTheRole(): void
    {
        $itemsByStore = [
            7  => [$this->item('/en_0.png', false, true, false), $this->item('/en_1.png', true, true, true)],
            13 => [$this->item('/all.png', true, true, true)],
        ];

        $this->writer($itemsByStore)->write(302);

        self::assertSame([
            7  => ['image' => '/en_1.png', 'small_image' => '/en_0.png', 'thumbnail' => '/en_1.png'],
            13 => ['image' => '/all.png', 'small_image' => '/all.png', 'thumbnail' => '/all.png'],
        ], $this->written);
    }

    public function testUnmarkedItemNeverTakesTheRole(): void
    {
        $itemsByStore = [
            4 => [$this->item('/manual.png', true, true, true, false), $this->item('/pl.png', true, true, true)],
            7 => [$this->item('/manual.png', true, true, true, false)],
        ];

        $this->writer($itemsByStore)->write(302);

        self::assertSame([
            4 => ['image' => '/pl.png', 'small_image' => '/pl.png', 'thumbnail' => '/pl.png'],
            7 => ['image' => null, 'small_image' => null, 'thumbnail' => null],
        ], $this->written);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $itemsByStore also the product's store views
     */
    private function writer(array $itemsByStore): NativeRoleWriter
    {
        $provider = $this->createMock(MediaVisibilityProvider::class);
        $provider->method('getItems')->willReturnCallback(
            static fn (int $productId, int $storeId): array => $itemsByStore[$storeId]
        );

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $codeById = array_flip(self::ATTRIBUTE_IDS);
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn(array_map('strval', array_keys($itemsByStore)));
        $connection->method('insertOnDuplicate')->willReturnCallback(
            function (string $table, array $data) use ($codeById): int {
                self::assertSame(302, $data['entity_id']);
                $this->written[$data['store_id']][$codeById[$data['attribute_id']]] = $data['value'];

                return 1;
            }
        );
        $connection->method('delete')->willReturnCallback(
            function (string $table, array $where) use ($codeById): int {
                self::assertSame(302, $where['entity_id = ?']);
                $this->written[$where['store_id = ?']][$codeById[$where['attribute_id = ?']]] = null;

                return 1;
            }
        );

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $eavConfig = $this->createMock(EavConfig::class);
        $eavConfig->method('getAttribute')->willReturnCallback(function (string $entityType, string $code) {
            $attribute = $this->createMock(AbstractAttribute::class);
            $attribute->method('getId')->willReturn(self::ATTRIBUTE_IDS[$code]);

            return $attribute;
        });

        return new NativeRoleWriter($provider, $resource, $eavConfig);
    }

    /**
     * @return array<string, string|bool>
     */
    private function item(string $file, bool $isBase, bool $isSmall, bool $isThumbnail, bool $marked = true): array
    {
        return [
            'file'         => $file,
            'is_base'      => $isBase,
            'is_small'     => $isSmall,
            'is_thumbnail' => $isThumbnail,
            'marked'       => $marked,
        ];
    }
}
