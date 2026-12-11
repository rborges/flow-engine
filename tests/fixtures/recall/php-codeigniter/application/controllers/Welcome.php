<?php

class Welcome extends CI_Controller
{
    public function index()
    {
        $this->load->library('mailer');
        $this->mailer->send();
    }

    public function send()
    {
    }
}
