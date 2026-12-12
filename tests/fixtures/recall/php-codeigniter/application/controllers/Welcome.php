<?php

class Welcome extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library('mailer');
        $this->load->model('user_model');
        $this->load->library('Report_builder', null, 'builder');
    }

    public function index()
    {
        $this->mailer->send();
    }

    public function show()
    {
        $this->user_model->find();
    }

    public function build()
    {
        $this->builder->run();
    }

    public function viaCallable()
    {
        return array_map([$this->mailer, 'send'], [1]);
    }

    public function send()
    {
    }

    public function find()
    {
    }

    public function run()
    {
    }
}
