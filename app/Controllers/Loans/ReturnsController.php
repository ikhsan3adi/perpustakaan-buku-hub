<?php

namespace App\Controllers\Loans;

use App\Libraries\QRGenerator;
use App\Models\BookModel;
use App\Models\FineModel;
use App\Models\FinesPerDayModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\I18n\Time;
use CodeIgniter\RESTful\ResourceController;

class ReturnsController extends ResourceController
{
    protected LoanModel $loanModel;
    protected FineModel $fineModel;
    protected MemberModel $memberModel;
    protected BookModel $bookModel;

    public function __construct()
    {
        $this->loanModel = new LoanModel;
        $this->fineModel = new FineModel;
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
            ->withFine()
            ->returned()
            ->search($keyword)
            ->orderBy('loans.id')
            ->paginate($itemPerPage, 'returns');

        $data = [
            'loans'         => $loans,
            'pager'         => $this->loanModel->pager,
            'currentPage'   => $this->request->getVar('page_returns') ?? 1,
            'itemPerPage'   => $itemPerPage,
            'search'        => $keyword,
        ];

        return view('returns/index', $data);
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
            ->withFine()
            ->returned()
            ->where('loans.uid', $uid)
            ->first();

        if (empty($loan)) {
            throw new PageNotFoundException('Loan not found');
        }

        if ($this->request->getGet('update-qr-code')) {
            $qrCode = (new QRGenerator())->generateForLoan($loan['uid'], $loan, $loan['title']);

            // delete former qr code
            deleteLoansQRCode($loan['qr_code']);

            $this->loanModel->update($loan['id'], ['qr_code' => $qrCode]);

            return redirect()->to("admin/returns/{$loan['uid']}");
        }

        $data = [
            'loan'         => $loan,
        ];

        return view('returns/show', $data);
    }

    public function searchLoan()
    {
        if ($this->request->isAJAX()) {
            $param = $this->request->getVar('param');

            if (empty($param)) return;

            $loans = $this->loanModel->withMemberAndBook()->active()->search($param)->findAll();

            if (empty($loans)) {
                return view('returns/loan', ['msg' => 'Loan not found']);
            }

            return view('returns/loan', ['loans' => $loans]);
        }

        return view('returns/search_loan');
    }

    /**
     * Return a new resource object, with default properties
     *
     * @return mixed
     */
    public function new()
    {
        $loanUid = $this->request->getVar('loan-uid');

        if (empty($loanUid)) {
            session()->setFlashdata(['msg' => 'Select loan first', 'error' => true]);
            return redirect()->to('admin/returns/new/search');
        }

        $loan = $this->loanModel
            ->withMemberAndBook()
            ->withBookDetails()
            ->active()
            ->where('loans.uid', $loanUid)
            ->first();

        if (empty($loan)) {
            throw new PageNotFoundException('Loan not found');
        }

        $data = [
            'loan'       => $loan,
            'validation' => \Config\Services::validation()
        ];

        return view('returns/create', $data);
    }

    /**
     * Create a new resource object, from "posted" parameters
     *
     * @return mixed
     */
    public function create()
    {
        $loan = $this->loanModel
            ->where('uid', $this->request->getVar('loan_uid'))
            ->where('return_date', null)
            ->first();

        if (empty($loan)) {
            throw new PageNotFoundException('Loan not found');
        }

        // Tanggal selalu dari server, bukan dari form.
        $returnDate = Time::now()->toDateTimeString();
        $daysLate = LoanModel::daysLate($loan['due_date'], $returnDate);

        $data = ['return_date' => $returnDate];

        if ($daysLate === 0) {
            $data['qr_code'] = null;
        }

        $db = $this->loanModel->db;
        $db->transBegin();

        try {
            // Syarat return_date mencegah denda ganda bila form terkirim dua kali.
            $isSaved = $this->loanModel->where('return_date', null)->update($loan['id'], $data)
                && $db->affectedRows() === 1;

            if ($isSaved && $daysLate > 0) {
                $isSaved = $this->fineModel->save([
                    'loan_id' => $loan['id'],
                    'fine_amount' => $daysLate * $loan['quantity'] * FinesPerDayModel::getAmount(),
                ]);
            }
        } catch (\Throwable $e) {
            log_message('error', 'Return failed: ' . $e->getMessage());
            $isSaved = false;
        }

        if (!$isSaved || $db->transStatus() === false) {
            $db->transRollback();
            $db->resetTransStatus();
            session()->setFlashdata(['msg' => 'Update failed', 'error' => true]);
            return redirect()->to('admin/returns/new?loan-uid=' . $loan['uid']);
        }

        $db->transCommit();

        if ($daysLate === 0) {
            deleteLoansQRCode($loan['qr_code']);
        }

        session()->setFlashdata(['msg' => 'Success', 'error' => false]);
        return redirect()->to('admin/returns');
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
        $loan = $this->loanModel
            ->withMemberAndBook()
            ->returned()
            ->where('loans.uid', $uid)
            ->first();

        if (empty($loan)) {
            throw new PageNotFoundException('Loan not found');
        }

        $qrCode = (new QRGenerator())->generateForLoan($loan['uid'], $loan, $loan['title']);

        $db = $this->loanModel->db;
        $db->transBegin();

        try {
            $isSaved = $this->loanModel->update($loan['id'], ['return_date' => null, 'qr_code' => $qrCode])
                && $this->fineModel->where('loan_id', $loan['id'])->delete()
                && $db->transStatus();
        } catch (\Throwable $e) {
            log_message('error', 'Return cancellation failed: ' . $e->getMessage());
            $isSaved = false;
        }

        if (!$isSaved) {
            $db->transRollback();
            $db->resetTransStatus();
            deleteLoansQRCode($qrCode);

            session()->setFlashdata(['msg' => 'Update failed', 'error' => true]);
            return redirect()->to('admin/returns/' . $loan['uid']);
        }

        $db->transCommit();
        deleteLoansQRCode($loan['qr_code']);

        session()->setFlashdata(['msg' => 'Success', 'error' => false]);
        return redirect()->to('admin/returns');
    }
}
