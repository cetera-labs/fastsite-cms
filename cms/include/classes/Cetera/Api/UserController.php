<?php
namespace Cetera\Api;

use Laminas\View\Model\JsonModel;
use Laminas\Authentication\Result;
use Cetera\UserAuthAdapter;
use Cetera\Event;
use Cetera\Application;

class UserController extends AbstractController
{
    /**
     * Вход открыт: иначе токен получить нечем.
     * @var string[]
     */
    protected $publicActions = ['default', 'auth'];

    /**
     * POST /api/user/auth - вход по логину и паролю, возвращает токен сессии back office.
     *
     * Для запросов к API этот токен не подходит: API проверяет JWT из /api/getToken.
     *
     * @return JsonModel
     */
    public function authAction()
    {
        if (!$this->checkParams(['login','password'])) {
            return $this->invalidParams();
        }
        
        $t = Application::getInstance()->getTranslator();
        
        $res = [
            'success' => false
        ];
        
        $result = Application::getInstance()->getAuth()->authenticate(new UserAuthAdapter($this->params)); 
        switch ($result->getCode())
        {
            case Result::FAILURE_IDENTITY_NOT_FOUND:
                $res['error']['message'] = $t->_('Пользователь не найден');
                Event::trigger(EVENT_CORE_BO_LOGIN_FAIL, ['message' => 'Login: '.$this->params['login'].', IP: '.$this->getIp().', через API']);
                break;
        
            case Result::FAILURE_CREDENTIAL_INVALID:
                $res['error']['message'] = $t->_('Неправильный пароль');
                Event::trigger(EVENT_CORE_BO_LOGIN_FAIL, ['message' => 'Login: '.$this->params['login'].', IP: '.$this->getIp().', через API']);
                break;
        
            case Result::SUCCESS:
                $res['success'] = true;
                $id = $result->getIdentity();
                $res['user_token'] = $id['user_id'].'|'.$id['uniq'];
                $res['user'] = Application::getInstance()->getUser()->boArray();
                Event::trigger(EVENT_CORE_BO_LOGIN_OK, ['message' => 'IP: '.$this->getIp().', через API']);
                break;
        }        
        
        return new JsonModel( $res );
    }     

}