<?php
/**
 * Fastsite CMS 3
 *
 * Корень REST API: проверка, что живы маршруты /api, и выдача токена.
 *
 * @package FastsiteCMS
 **/

namespace Cetera\Api;

use Laminas\View\Model\JsonModel;

/**
 * @package FastsiteCMS
 */
class IndexController extends AbstractController
{
    /** Файл описания API в корне пакета CMS: его генерирует dev/gen-spec.php */
    public const SPEC_FILE = 'openapi.yaml';

    /**
     * Адрес открыт: по нему проверяют, что API на сайте отвечает. Описание API тоже
     * читают без токена - по нему агент узнаёт параметры до получения доступа.
     * Выдача токена открыта во всех контроллерах - её объявляет ALWAYS_PUBLIC в AbstractController.
     * @var string[]
     */
    protected $publicActions = ['default', 'index', 'getList', 'spec'];

    /**
     * GET /api - ответ есть, но без данных. POST /api/getToken выдаёт токен.
     *
     * @return JsonModel
     */
    public function indexAction()
    {
        return new JsonModel(['response' => true]);
    }

    /**
     * Действия в адресе нет, поэтому родитель вызывает getList(), а не indexAction().
     *
     * @return JsonModel
     */
    public function getList()
    {
        return $this->indexAction();
    }

    /**
     * GET /api/spec - это описание в формате OpenAPI 3.1
     *
     * Отдаёт openapi.yaml текстом YAML. Файл один и в репозитории, и на сайте, поэтому
     * описание сверяют с кодом тем же тестом, что и поведение API.
     * Действие возвращает строку, и cms/fo.php пропускает её мимо JsonStrategy.
     *
     * @return string
     * @throws NotFound с кодом 404, если файла на сайте нет
     */
    public function specAction()
    {
        $file = realpath(CMSROOT . '../' . self::SPEC_FILE);

        if (!$file || !is_readable($file)) {
            throw new NotFound(\Cetera\Exception\CMS::FILE_NOT_FOUND, self::SPEC_FILE);
        }

        $this->getResponse()->getHeaders()
            ->addHeaderLine('Content-Type', 'text/yaml; charset=UTF-8');

        return (string)file_get_contents($file);
    }
}
