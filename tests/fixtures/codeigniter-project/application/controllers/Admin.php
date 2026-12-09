<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Admin extends CI_Controller
{
    public function report()
    {
        $this->load->library('mailer', ['smtp' => true], 'mail');
        $this->load->model('user_model');

        $this->mail->send($this->user_model->find(2));
    }
}
