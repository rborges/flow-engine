<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Welcome extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library('mailer');
        $this->load->model('user_model', 'users');
        $this->channel = $this->mailer;
    }

    public function index()
    {
        $user = $this->users->find(1);
        $this->mailer->send($user);
    }

    public function notify()
    {
        $this->channel->send(null);
    }

    public function newsletter()
    {
        // Biblioteca do core do CodeIgniter: não é classe do projeto.
        $this->load->library('email');
        $this->email->send();
    }
}
