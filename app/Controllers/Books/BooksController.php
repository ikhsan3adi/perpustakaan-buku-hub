<?php

namespace App\Controllers\Books;

use App\Models\BookModel;
use App\Models\CategoryModel;
use App\Models\LoanModel;
use App\Models\RackModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\RESTful\ResourceController;

class BooksController extends ResourceController
{
    protected BookModel $bookModel;
    protected CategoryModel $categoryModel;
    protected RackModel $rackModel;
    protected LoanModel $loanModel;

    public function __construct()
    {
        $this->bookModel = new BookModel;
        $this->categoryModel = new CategoryModel;
        $this->rackModel = new RackModel;
        $this->loanModel = new LoanModel;

        helper('upload');
    }

    /**
     * Return an array of resource objects, themselves in array format
     *
     * @return mixed
     */
    public function index()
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

        return view('books/index', $data);
    }

    /**
     * Return the properties of a resource object
     *
     * @return mixed
     */
    public function show($slug = null)
    {
        $book = $this->bookModel
            ->withDetails()
            ->where('slug', $slug)->first();

        if (empty($book)) {
            throw new PageNotFoundException('Book with slug \'' . $slug . '\' not found');
        }

        $loanCount = $this->loanModel->borrowedQuantity($book['id']);
        $bookStock = $book['quantity'] - $loanCount;

        $data = [
            'book'      => $book,
            'loanCount' => $loanCount,
            'bookStock' => $bookStock
        ];

        return view('books/show', $data);
    }

    /**
     * Return a new resource object, with default properties
     *
     * @return mixed
     */
    public function new()
    {
        $categories = $this->categoryModel->findAll();
        $racks = $this->rackModel->findAll();

        $data = [
            'categories' => $categories,
            'racks'      => $racks,
            'validation' => \Config\Services::validation(),
        ];

        return view('books/create', $data);
    }

    /**
     * Create a new resource object, from "posted" parameters
     *
     * @return mixed
     */
    public function create()
    {
        if (!$this->validate([
            'cover'     => 'is_image[cover]|mime_in[cover,image/jpg,image/jpeg,image/gif,image/png,image/webp]|max_size[cover,5120]',
            'title'     => 'required|string|max_length[127]',
            'author'    => 'required|alpha_numeric_punct|max_length[64]',
            'publisher' => 'required|string|max_length[64]',
            'isbn'      => 'required|numeric|min_length[10]|max_length[13]',
            'year'      => 'required|numeric|min_length[4]|max_length[4]|less_than_equal_to[2100]',
            'rack'      => 'required|numeric',
            'category'  => 'required|numeric',
            'stock'     => 'required|numeric|greater_than_equal_to[1]',
        ])) {
            $categories = $this->categoryModel->findAll();
            $racks = $this->rackModel->findAll();

            $data = [
                'categories' => $categories,
                'racks'      => $racks,
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            return view('books/create', $data);
        }

        $coverImage = $this->request->getFile('cover');

        if ($coverImage->getError() != 4) {
            $coverImageFileName = uploadBookCover($coverImage);
        }

        $slug = url_title($this->request->getVar('title') . ' ' . rand(0, 1000), '-', true);

        if (!$this->bookModel->saveWithStock([
            'slug' => $slug,
            'title' => $this->request->getVar('title'),
            'author' => $this->request->getVar('author'),
            'publisher' => $this->request->getVar('publisher'),
            'isbn' => $this->request->getVar('isbn'),
            'year' => $this->request->getVar('year'),
            'rack_id' => $this->request->getVar('rack'),
            'category_id' => $this->request->getVar('category'),
            'book_cover' => $coverImageFileName ?? null,
        ], (int) $this->request->getVar('stock'))) {
            deleteBookCover($coverImageFileName ?? null);

            $categories = $this->categoryModel->findAll();
            $racks = $this->rackModel->findAll();

            $data = [
                'categories' => $categories,
                'racks'      => $racks,
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            session()->setFlashdata(['msg' => 'Insert failed']);
            return view('books/create', $data);
        }

        session()->setFlashdata(['msg' => 'Insert new book successful']);
        return redirect()->to('admin/books');
    }

    /**
     * Return the editable properties of a resource object
     *
     * @return mixed
     */
    public function edit($slug = null)
    {
        $book = $this->bookModel
            ->withDetails()
            ->where('slug', $slug)->first();

        if (empty($book)) {
            throw new PageNotFoundException('Book with slug \'' . $slug . '\' not found');
        }

        $categories = $this->categoryModel->findAll();
        $racks = $this->rackModel->findAll();

        $data = [
            'book'       => $book,
            'categories' => $categories,
            'racks'      => $racks,
            'validation' => \Config\Services::validation(),
        ];

        return view('books/edit', $data);
    }

    /**
     * Add or update a model resource, from "posted" properties
     *
     * @return mixed
     */
    public function update($slug = null)
    {
        $book = $this->bookModel->where('slug', $slug)->first();

        if (empty($book)) {
            throw new PageNotFoundException('Book with slug \'' . $slug . '\' not found');
        }

        // Stok total tidak boleh lebih kecil dari yang sedang dipinjam.
        $minStock = max(1, $this->loanModel->borrowedQuantity($book['id']));

        if (!$this->validate([
            'cover'     => 'is_image[cover]|mime_in[cover,image/jpg,image/jpeg,image/gif,image/png,image/webp]|max_size[cover,5120]',
            'title'     => 'required|string|max_length[127]',
            'author'    => 'required|alpha_numeric_punct|max_length[64]',
            'publisher' => 'required|string|max_length[64]',
            'isbn'      => 'required|numeric|min_length[10]|max_length[13]',
            'year'      => 'required|numeric|min_length[4]|max_length[4]|less_than_equal_to[2100]',
            'rack'      => 'required|numeric',
            'category'  => 'required|numeric',
            'stock'     => "required|numeric|greater_than_equal_to[{$minStock}]",
        ])) {
            $categories = $this->categoryModel->findAll();
            $racks = $this->rackModel->findAll();

            $data = [
                'book'       => $book,
                'categories' => $categories,
                'racks'      => $racks,
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            return view('books/edit', $data);
        }

        $coverImage = $this->request->getFile('cover');

        $isCoverChanged = $coverImage->getError() != 4;
        $coverImageFileName = $isCoverChanged ? uploadBookCover($coverImage) : $book['book_cover'];

        $slug = $this->request->getVar('title') != $book['title']
            ? url_title($this->request->getVar('title') . ' ' . rand(0, 1000), '-', true)
            : $book['slug'];

        if (!$this->bookModel->saveWithStock([
            'id'  => $book['id'],
            'slug' => $slug,
            'title' => $this->request->getVar('title'),
            'author' => $this->request->getVar('author'),
            'publisher' => $this->request->getVar('publisher'),
            'isbn' => $this->request->getVar('isbn'),
            'year' => $this->request->getVar('year'),
            'rack_id' => $this->request->getVar('rack'),
            'category_id' => $this->request->getVar('category'),
            'book_cover' => $coverImageFileName ?? null,
        ], (int) $this->request->getVar('stock'))) {
            if ($isCoverChanged) {
                deleteBookCover($coverImageFileName);
            }

            $categories = $this->categoryModel->findAll();
            $racks = $this->rackModel->findAll();

            $data = [
                'book'       => $book,
                'categories' => $categories,
                'racks'      => $racks,
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            session()->setFlashdata(['msg' => 'Update failed']);
            return view('books/edit', $data);
        }

        // Sampul lama baru dihapus setelah data tersimpan.
        if ($isCoverChanged) {
            deleteBookCover($book['book_cover']);
        }

        session()->setFlashdata(['msg' => 'Update book successful']);
        return redirect()->to('admin/books');
    }

    /**
     * Delete the designated resource object from the model
     *
     * @return mixed
     */
    public function delete($slug = null)
    {
        $book = $this->bookModel->where('slug', $slug)->first();

        if (empty($book)) {
            throw new PageNotFoundException('Book with slug \'' . $slug . '\' not found');
        }

        if ($this->loanModel->borrowedQuantity($book['id']) > 0) {
            session()->setFlashdata(['msg' => 'Book cannot be deleted while it is still on loan', 'error' => true]);
            return redirect()->back();
        }

        if (!$this->bookModel->deleteWithStock($book['id'])) {
            session()->setFlashdata(['msg' => 'Failed to delete book', 'error' => true]);
            return redirect()->back();
        }

        // delete former image file
        deleteBookCover($book['book_cover']);

        session()->setFlashdata(['msg' => 'Book deleted successfully']);
        return redirect()->to('admin/books');
    }
}
