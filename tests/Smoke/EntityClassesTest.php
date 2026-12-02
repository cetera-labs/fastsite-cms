<?php
namespace Cetera\Tests\Smoke;

use Cetera\ObjectDefinition;
use Cetera\Tests\Support\Cms;
use PHPUnit\Framework\TestCase;

/**
 * Классы сущностей ядро пишет по таблице types_fields (Cetera\ORM\Mapping\Driver::generateClasses()),
 * а метаданные ORM собирает по колонкам БД. Если классы не пересобрать после изменения полей, Doctrine
 * не находит свойство и падает на чтении первой же строки: «Property Cetera\Entity\Materials::$text
 * does not exist». Так выходит на свежей установке, где поля приходят из дампа SQL мимо
 * ObjectDefinition::addField().
 */
final class EntityClassesTest extends TestCase
{
    public function testEntityClassesHaveEveryMappedField(): void
    {
        $em = Cms::app()->getEntityManager();

        $missing = [];
        $fields = 0;
        foreach (ObjectDefinition::enum() as $od) {
            $class = $od->getEntityClassName();
            $this->assertTrue(class_exists($class), 'Класс объекта «' . $od->getTable() . '» не сгенерирован');

            foreach ($em->getClassMetadata($class)->getFieldNames() as $field) {
                $fields++;
                if (!property_exists($class, $field)) {
                    $missing[] = $class . '::$' . $field;
                }
            }
        }

        $this->assertGreaterThan(0, $fields, 'Ядро не нашло ни одного объекта');
        $this->assertSame([], $missing, 'В классах объектов нет свойств: ' . implode(', ', $missing));
    }
}
