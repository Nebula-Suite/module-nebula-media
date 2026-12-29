<?php

declare(strict_types=1);

namespace Nebula\Media\Test\Unit\Model\Usage;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Nebula\Media\Model\Usage\ContentFieldUsageSource;
use Nebula\Media\Model\Usage\CoreContentFields;
use Nebula\Media\Model\Usage\MediaReferenceMatcher;
use PHPUnit\Framework\TestCase;

class ContentFieldUsageSourceTest extends TestCase
{
    public function testNamesAPageAndABlockThatShareAnId(): void
    {
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('quoteIdentifier')->willReturnArgument(0);
        $connection->method('quoteInto')->willReturnArgument(0);
        $connection->method('query')->willReturnCallback(function (): \Zend_Db_Statement_Interface {
            $statement = $this->createStub(\Zend_Db_Statement_Interface::class);
            $statement->method('fetch')->willReturnOnConsecutiveCalls(
                ['id' => 5, 'title' => 'Five', 'value' => '{{media url="wysiwyg/a.jpg"}}'],
                false
            );

            return $statement;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $fields = $this->createStub(CoreContentFields::class);
        $fields->method('get')->willReturn(['cms_page' => ['content'], 'cms_block' => ['content']]);

        $source = new ContentFieldUsageSource(
            $resource,
            $this->createStub(EavConfig::class),
            $fields,
            new MediaReferenceMatcher()
        );

        $this->assertCount(2, $source->findUsages(['wysiwyg/a.jpg'])['wysiwyg/a.jpg']);
    }
}
