<?php

namespace App\Controllers;

use App\Services\UserService;

final class Auth extends BaseController
{
    public function login()
    {
        $data = ['mode' => 'login', 'error' => null];
        if (strtolower($this->request->getMethod()) === 'post') {
            if (! $this->validate(['username' => 'required|max_length[40]', 'password' => 'required|max_length[100]'])) {
                $data['error'] = 'Enter your username and password.';
                return view('customer/auth', $data);
            }
            $user = (new UserService())->authenticate((string) $this->request->getPost('username'), (string) $this->request->getPost('password'));
            if ($user === null) {
                $data['error'] = 'The username or password was not recognized.';
                return view('customer/auth', $data);
            }
            session()->regenerate(true);
            session()->set(['userId' => $user['id'], 'user' => $user['name'], 'role' => $user['role'], 'department' => $user['department']]);
            return redirect()->to($user['role'] === 'resident' ? '/vegetables' : '/dashboard');
        }
        return view('customer/auth', $data);
    }

    public function register()
    {
        $data = ['mode' => 'register', 'error' => null];
        if (strtolower($this->request->getMethod()) === 'post') {
            $rules = ['name' => 'required|min_length[2]|max_length[80]', 'username' => 'required|alpha_numeric|min_length[3]|max_length[30]', 'password' => 'required|min_length[8]|max_length[100]', 'password_confirm' => 'required|matches[password]'];
            if (! $this->validate($rules)) {
                $data['error'] = implode(' ', $this->validator->getErrors());
                return view('customer/auth', $data);
            }
            $result = (new UserService())->registerResident((string) $this->request->getPost('username'), (string) $this->request->getPost('name'), (string) $this->request->getPost('password'));
            if (! $result['ok']) {
                $data['error'] = $result['error'];
                return view('customer/auth', $data);
            }
            $user = $result['user'];
            session()->regenerate(true);
            session()->set(['userId' => $user['id'], 'user' => $user['name'], 'role' => $user['role'], 'department' => $user['department']]);
            return redirect()->to('/vegetables');
        }
        return view('customer/auth', $data);
    }

    public function logout()
    {
        session()->destroy();
        return redirect()->to('/');
    }
}
