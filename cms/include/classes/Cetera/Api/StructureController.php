<?php
/**
 * Fastsite CMS 3
 *
 * Структура сайта для внешнего доступа: схема контента (типы материалов, поля, разделы).
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Cetera\SiteSchema;
use Laminas\View\Model\JsonModel;

/**
 * Отдаёт схему контента сайта, собранную классом Cetera\SiteSchema.
 *
 * Маршруты заданы в cms/fo.php: "/api[/:controller][/:action][/:id]".
 *
 * Действия открыты без токена: в схеме только структура сайта, ни одного значения
 * полей. Контент и запись требуют авторизации - см. Cetera\Api\AbstractController.
 *
 * @package FastsiteCMS
 */
class StructureController extends AbstractController
{
    /**
     * Схема контента открыта: агент читает её до того, как получит токен.
     * @var string[]
     */
    protected $publicActions = ['default', 'getList', 'types', 'catalogs', 'download'];

    /**
     * GET /api/structure - схема целиком.
     *
     * @return JsonModel
     */
    public function getList()
    {
        return new JsonModel(SiteSchema::get());
    }

    /**
     * GET /api/structure/types - только типы материалов и их поля.
     *
     * @return JsonModel
     */
    public function typesAction()
    {
        $schema = new SiteSchema();

        return new JsonModel([
            'about' => 'Типы материалов сайта и их поля. Полная схема - GET /api/structure',
            'materialTypes' => $schema->types(),
        ]);
    }

    /**
     * GET /api/structure/catalogs - только дерево разделов.
     *
     * @return JsonModel
     */
    public function catalogsAction()
    {
        $schema = new SiteSchema();

        return new JsonModel([
            'about' => 'Дерево разделов сайта от корня. Полная схема - GET /api/structure',
            'catalogs' => $schema->catalogs(),
        ]);
    }

    /**
     * GET /api/structure/download - схема файлом site-schema.json.
     *
     * @return JsonModel
     */
    public function downloadAction()
    {
        $this->getResponse()
            ->getHeaders()
            ->addHeaderLine('Content-Disposition', 'attachment; filename="site-schema.json"');

        return $this->getList();
    }
}
