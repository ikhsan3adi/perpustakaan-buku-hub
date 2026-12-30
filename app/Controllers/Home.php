<?php

namespace App\Controllers;

use App\Models\BookModel;

class Home extends BaseController
{
    protected BookModel $bookModel;

    public function __construct()
    {
        $this->bookModel = new BookModel;
    }

    public function index(): string
    {
        return view('home/home');
    }

    public function book(): string
    {
        $itemPerPage = 20;

        $books = $this->bookModel
            ->withDetails()
            ->search($this->request->getGet('search'))
            ->paginate($itemPerPage, 'books');

        $data = [
            'books'         => $books,
            'pager'         => $this->bookModel->pager,
            'currentPage'   => $this->request->getVar('page_books') ?? 1,
            'itemPerPage'   => $itemPerPage,
            'search'        => $this->request->getGet('search')
        ];

        return view('home/book', $data);
    }
}
