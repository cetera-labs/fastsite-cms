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
    /**
     * Адрес открыт: по нему проверяют, что API на сайте отвечает. Выдача токена
     * открыта во всех контроллерах - её объявляет ALWAYS_PUBLIC в AbstractController.
     * @var string[]
     */
    protected $publicActions = ['default', 'index', 'getList'];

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
}
