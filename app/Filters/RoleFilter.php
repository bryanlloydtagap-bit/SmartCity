<?php

namespace App\Filters;

use App\Services\UserService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

final class RoleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $roles = null)
    {
        $role = session('role');
        $userId = session('userId');
        if (! is_string($role) || ! is_string($userId) || $userId === '') return redirect()->to('/login');
        $user = (new UserService())->find($userId);
        if ($user === null || ! $user['active']) { session()->destroy(); return redirect()->to('/login'); }
        if ($role !== $user['role']) {
            session()->set(['role' => $user['role'], 'user' => $user['name'], 'department' => $user['department']]);
            $role = $user['role'];
        }
        if ($roles !== null && ! in_array($role, (array) $roles, true)) {
            return service('response')->setStatusCode(403)->setBody('You do not have permission to access this page.');
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void {}
}
