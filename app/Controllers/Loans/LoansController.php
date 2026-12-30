<?php

namespace App\Controllers\Loans;

use App\Libraries\QRGenerator;
use App\Models\BookModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Method;
use CodeIgniter\I18n\Time;
use CodeIgniter\RESTful\ResourceController;

class LoansController extends ResourceController
{
    protected LoanModel $loanModel;
    protected MemberModel $memberModel;
    protected BookModel $bookModel;

    public function __construct()
    {
        $this->loanModel = new LoanModel;
        $this->memberModel = new MemberModel;
        $this->bookModel = new BookModel;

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

        $keyword = $this->request->getGet('search');

        $loans = $this->loanModel
            ->withMemberAndBook()
            ->active()
            ->search($keyword)
            ->orderBy('loans.id')
            ->paginate($itemPerPage, 'loans');

        $data = [
            'loans'         => $loans,
            'pager'         => $this->loanModel->pager,
            'currentPage'   => $this->request->getVar('page_loans') ?? 1,
            'itemPerPage'   => $itemPerPage,
            'search'        => $keyword
        ];

        return view('loans/index', $data);
    }

    /**
     * Return the properties of a resource object
     *
     * @return mixed
     */
    public function show($uid = null)
    {
        $loan = $this->loanModel
            ->withMemberAndBook()
            ->withBookDetails()
            ->where('loans.uid', $uid)
            ->first();

        if (empty($loan)) {
            throw new PageNotFoundException('Loan not found');
        }

        if ($this->request->getGet('update-qr-code') && $loan['return_date'] == null) {
            $qrCode = (new QRGenerator())->generateForLoan($loan['uid'], $loan, $loan['title']);

            // delete former qr code
            deleteLoansQRCode($loan['qr_code']);

            $this->loanModel->update($loan['id'], ['qr_code' => $qrCode]);

            return redirect()->to("admin/loans/{$loan['uid']}");
        }

        $data = [
            'loan'         => $loan,
        ];

        return view('loans/show', $data);
    }

    public function searchMember()
    {
        if ($this->request->isAJAX()) {
            $param = $this->request->getVar('param');

            if (empty($param)) return;

            $members = $this->memberModel->search($param)->findAll();

            if (empty($members)) {
                return view('loans/member', ['msg' => 'Member not found']);
            }

            return view('loans/member', ['members' => $members]);
        }

        return view('loans/search_member');
    }

    public function searchBook()
    {
        if ($this->request->isAJAX()) {
            $param = $this->request->getVar('param');
            $memberUid = $this->request->getVar('memberUid');

            if (empty($param)) return;

            if (empty($memberUid)) {
                return view('loans/book', ['msg' => 'Member UID is empty']);
            }

            $books = $this->bookModel->withDetails()->search($param)->findAll();

            if (empty($books)) {
                return view('loans/book', ['msg' => 'Book not found']);
            }

            $books = $this->addRemainingStock($books);

            return view('loans/book', ['books' => $books, 'memberUid' => $memberUid]);
        }

        $memberUid = $this->request->getVar('member-uid');

        if (empty($memberUid)) {
            session()->setFlashdata(['msg' => 'Select member first', 'error' => true]);
            return redirect()->to('admin/loans/new/members/search');
        }

        $member = $this->memberModel->where('uid', $memberUid)->first();

        if (empty($member)) {
            session()->setFlashdata(['msg' => 'Member not found', 'error' => true]);
            return redirect()->to('admin/loans/new/members/search');
        }

        return view('loans/search_book', ['member' => $member]);
    }

    protected function addRemainingStock(array $books): array
    {
        $borrowed = $this->loanModel->borrowedQuantities(array_column($books, 'id'));

        return array_map(static function ($book) use ($borrowed) {
            $book['stock'] = (int) $book['quantity'] - ($borrowed[$book['id']] ?? 0);

            return $book;
        }, $books);
    }

    /**
     * Return a new resource object, with default properties
     *
     * @return mixed
     */
    public function new($validation = null, $oldInput = null)
    {
        if ($this->request->getMethod() !== Method::POST) {
            return redirect()->to('admin/loans/new/members/search');
        }

        $member = $this->memberModel
            ->where('uid', $this->request->getVar('member_uid'))
            ->first();

        $bookSlugs = $this->request->getVar('slugs');

        if (empty($bookSlugs)) {
            return redirect()->back();
        }

        $books = $this->addRemainingStock(
            $this->bookModel->withDetails()->whereIn('books.slug', $bookSlugs)->findAll()
        );

        $data = [
            'books'      => $books,
            'member'     => $member,
            'validation' => $validation ?? \Config\Services::validation(),
            'oldInput'   => $oldInput,
        ];

        return view('loans/create', $data);
    }

    /**
     * Create a new resource object, from "posted" parameters
     *
     * @return mixed
     */
    public function create()
    {
        $validation = [
            'member_uid' => 'required|string|max_length[64]',
        ];

        $bookSlugs = $this->request->getVar('slugs') or die();

        $bookSlugs = array_values(array_unique($bookSlugs));

        foreach ($bookSlugs as $slug) {
            $validation['quantity-' . $slug] = 'required|numeric|integer|greater_than[0]|less_than_equal_to[10]';
            $validation['duration-' . $slug] = 'required|numeric|integer|greater_than[0]|less_than_equal_to[30]';
        }

        if (!$this->validate($validation)) {
            return $this->new(\Config\Services::validation(), $this->request->getVar());
        }

        $memberUid = $this->request->getVar('member_uid') or die();

        $member = $this->memberModel->where('uid', $memberUid)->first();

        if (empty($member)) {
            session()->setFlashdata(['msg' => 'Member not found']);
            return redirect()->to('admin/loans/new/members/search');
        }

        $books = [];

        foreach ($bookSlugs as $slug) {
            $book = $this->bookModel->where('slug', $slug)->first();

            if (empty($book)) {
                session()->setFlashdata(['msg' => 'Book not found', 'error' => true]);
                return redirect()->to('admin/loans/new/members/search');
            }

            $books[$slug] = $book;
        }

        $newLoanIds = [];
        $qrCodes = [];
        $db = $this->loanModel->db;

        $db->transBegin();

        try {
            // Kunci semua baris stok lebih dulu agar dua peminjaman bersamaan
            // tidak sama-sama lolos pengecekan stok.
            $stockRows = $db->query(
                'SELECT book_id, quantity FROM ' . $db->prefixTable('book_stock') . ' WHERE book_id IN ? ORDER BY id FOR UPDATE',
                [array_column($books, 'id')]
            )->getResultArray();
            $stocks = array_column($stockRows, 'quantity', 'book_id');

            $validator = \Config\Services::validation();
            $isStockEnough = true;

            foreach ($books as $slug => $book) {
                $remaining = max(0, (int) ($stocks[$book['id']] ?? 0) - $this->loanModel->borrowedQuantity($book['id']));

                if ((int) $this->request->getVar('quantity-' . $slug) > $remaining) {
                    $validator->setError('quantity-' . $slug, "Stok tidak mencukupi. Tersisa: {$remaining}");
                    $isStockEnough = false;
                }
            }

            if (!$isStockEnough) {
                $db->transRollback();
                $db->resetTransStatus();
                return $this->new($validator, $this->request->getVar());
            }

            $qrGenerator = new QRGenerator();

            foreach ($books as $slug => $book) {
                $loanUid = bin2hex(random_bytes(20));

                $qrCode = $qrGenerator->generateForLoan($loanUid, $member, $book['title']);
                $qrCodes[] = $qrCode;

                $newLoanIds[] = $this->loanModel->insert([
                    'book_id' => $book['id'],
                    'quantity' => $this->request->getVar('quantity-' . $slug),
                    'member_id' => $member['id'],
                    'uid' => $loanUid,
                    'loan_date' => Time::now()->toDateTimeString(),
                    'due_date' => Time::now()->addDays((int) $this->request->getVar('duration-' . $slug))->toDateTimeString(),
                    'qr_code' => $qrCode,
                ]);
            }

            if ($db->transStatus() === false || in_array(false, $newLoanIds, true)) {
                throw new \RuntimeException('Failed to save loans');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            $db->resetTransStatus();
            array_map('deleteLoansQRCode', $qrCodes);
            log_message('error', 'Loan creation failed: ' . $e->getMessage());

            session()->setFlashdata(['msg' => 'Failed to create loan', 'error' => true]);
            return redirect()->to('admin/loans/new/members/search');
        }

        $newLoans = $this->loanModel->withMemberAndBook()->whereIn('loans.id', $newLoanIds)->findAll();

        return view('loans/result', [
            'newLoans'  => $newLoans
        ]);
    }

    /**
     * Return the editable properties of a resource object
     *
     * @return mixed
     */
    // public function edit($uid = null)
    // {
    //! Not implemented
    // }

    /**
     * Add or update a model resource, from "posted" properties
     *
     * @return mixed
     */
    // public function update($uid = null)
    // {
    //! Not implemented
    // }

    /**
     * Delete the designated resource object from the model
     *
     * @return mixed
     */
    public function delete($uid = null)
    {
        $loan = $this->loanModel->where('uid', $uid)->first();

        if (empty($loan)) {
            throw new PageNotFoundException('Loan not found');
        };

        if (!$this->loanModel->delete($loan['id'])) {
            session()->setFlashdata(['msg' => 'Failed to delete loan', 'error' => true]);
            return redirect()->back();
        }

        deleteLoansQRCode($loan['qr_code']);

        session()->setFlashdata(['msg' => 'Loan deleted successfully']);
        return redirect()->to('admin/loans');
    }
}
