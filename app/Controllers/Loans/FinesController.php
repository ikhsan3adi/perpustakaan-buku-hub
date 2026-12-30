<?php

namespace App\Controllers\Loans;

use App\Models\BookModel;
use App\Models\FineModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\I18n\Time;
use CodeIgniter\RESTful\ResourceController;

class FinesController extends ResourceController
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
        $paidOffFilter = ($this->request->getVar('paid-off') ?? 'false') === 'true';

        $fines = $this->loanModel
            ->withMemberAndBook()
            ->withFine('INNER')
            ->returned()
            ->where('COALESCE(fines.amount_paid, 0) ' . ($paidOffFilter ? '>=' : '<') . ' fines.fine_amount', null, false)
            ->search($keyword)
            ->orderBy('loans.id')
            ->paginate($itemPerPage, 'fines');

        $data = [
            'paidOffFilter' => $paidOffFilter,
            'fines'         => $fines,
            'pager'         => $this->loanModel->pager,
            'currentPage'   => $this->request->getVar('page_fines') ?? 1,
            'itemPerPage'   => $itemPerPage,
            'search'        => $keyword
        ];

        return view('fines/index', $data);
    }

    public function searchReturn()
    {
        if ($this->request->isAJAX()) {
            $param = $this->request->getVar('param');

            if (empty($param)) return;

            $returns = $this->loanModel
                ->withMemberAndBook()
                ->withFine('INNER')
                ->returned()
                ->search($param)
                ->findAll();

            if (empty($returns)) {
                return view('fines/return', ['msg' => 'Loan not found']);
            }

            return view('fines/return', ['returns' => $returns]);
        }

        return view('fines/search_return');
    }

    public function pay($uid = null, $validation = null, $oldInput = null)
    {
        $return = $this->findUnpaidReturn($uid);

        if (empty($return)) {
            throw new PageNotFoundException('Return not found');
        }

        return view('fines/pay', [
            'validation' => $validation ?? \Config\Services::validation(),
            'oldInput'   => $oldInput,
            'return'     => $return
        ]);
    }

    private function findUnpaidReturn(?string $uid): ?array
    {
        return $this->loanModel
            ->withMemberAndBook()
            ->withBookDetails()
            ->withFine('INNER')
            ->returned()
            ->where('fines.paid_at', null)
            ->where('loans.uid', $uid)
            ->first();
    }

    /**
     * Return a new resource object, with default properties
     *
     * @return mixed
     */
    // public function new()
    // {
    //! Not implemented
    // }

    /**
     * Create a new resource object, from "posted" parameters
     *
     * @return mixed
     */
    // public function create()
    // {
    //! Not implemented
    // }

    /**
     * Return the editable properties of a resource object
     *
     * @return mixed
     */
    // public function edit($id = null)
    // {
    //! Not implemented
    // }

    /**
     * Add or update a model resource, from "posted" properties
     *
     * @return mixed
     */
    public function update($uid = null)
    {
        if (!$this->validate([
            'nominal'  => 'required|numeric|greater_than_equal_to[1000]'
        ])) {
            return $this->pay($uid, \Config\Services::validation(), $this->request->getVar());
        }

        $return = $this->findUnpaidReturn($uid);

        if (empty($return)) {
            throw new PageNotFoundException('Return not found');
        }

        $db = $this->loanModel->db;
        $db->transBegin();

        try {
            // Kunci baris denda agar dua pembayaran bersamaan sama-sama tercatat.
            $fine = $db->query(
                'SELECT fine_amount, amount_paid, paid_at FROM ' . $db->prefixTable('fines') . ' WHERE id = ? FOR UPDATE',
                [$return['fine_id']]
            )->getRowArray();

            $newAmountPaid = (int) $fine['amount_paid'] + (int) $this->request->getVar('nominal');
            $isPaidOff = $newAmountPaid >= (int) $fine['fine_amount'];

            $isSaved = $fine['paid_at'] === null && $this->fineModel->update($return['fine_id'], [
                'amount_paid' => $newAmountPaid,
                'paid_at'     => $isPaidOff ? Time::now()->toDateTimeString() : null,
            ]);

            if ($isSaved && $isPaidOff) {
                $isSaved = $this->loanModel->update($return['id'], ['qr_code' => null]);
            }

            $isSaved = $isSaved && $db->transStatus();
        } catch (\Throwable $e) {
            log_message('error', 'Fine payment failed: ' . $e->getMessage());
            $isSaved = false;
        }

        if (!$isSaved) {
            $db->transRollback();
            $db->resetTransStatus();
            session()->setFlashdata(['msg' => 'Update failed', 'error' => true]);
            return redirect()->to('admin/fines');
        }

        $db->transCommit();

        if ($isPaidOff) {
            deleteLoansQRCode($return['qr_code']);
        }

        session()->setFlashdata(['msg' => 'Update fine successful']);
        return redirect()->to('admin/fines');
    }

    /**
     * Delete the designated resource object from the model
     *
     * @return mixed
     */
    // public function delete($id = null)
    // {
    //! Not implemented
    // }
}
