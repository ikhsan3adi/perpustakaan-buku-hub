<?php

namespace App\Controllers\Members;

use App\Libraries\QRGenerator;
use App\Models\BookModel;
use App\Models\BookStockModel;
use App\Models\FineModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\RESTful\ResourceController;

class MembersController extends ResourceController
{
    protected MemberModel $memberModel;
    protected BookModel $bookModel;
    protected BookStockModel $bookStockModel;
    protected LoanModel $loanModel;
    protected FineModel $fineModel;

    public function __construct()
    {
        $this->memberModel = new MemberModel;
        $this->bookModel = new BookModel;
        $this->bookStockModel = new BookStockModel;
        $this->loanModel = new LoanModel;
        $this->fineModel = new FineModel;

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

        $members = $this->memberModel
            ->search($this->request->getGet('search'))
            ->paginate($itemPerPage, 'members');

        $data = [
            'members'           => $members,
            'pager'             => $this->memberModel->pager,
            'currentPage'       => $this->request->getVar('page_members') ?? 1,
            'itemPerPage'       => $itemPerPage,
            'search'            => $this->request->getGet('search')
        ];

        return view('members/index', $data);
    }

    /**
     * Return the properties of a resource object
     *
     * @return mixed
     */
    public function show($uid = null)
    {
        $member = $this->memberModel->where('uid', $uid)->first();

        if (empty($member)) {
            throw new PageNotFoundException('Member not found');
        }

        $loans = $this->loanModel->where([
            'member_id' => $member['id'],
            'return_date' => null
        ])->findAll();

        $returnCount = $this->loanModel
            ->where('member_id', $member['id'])
            ->where('return_date IS NOT NULL')
            ->countAllResults();

        $fines = $this->loanModel
            ->select('SUM(fines.amount_paid) AS paid, SUM(GREATEST(CAST(fines.fine_amount AS SIGNED) - COALESCE(fines.amount_paid, 0), 0)) AS unpaid', false)
            ->join('fines', 'fines.loan_id = loans.id AND fines.deleted_at IS NULL', 'INNER', false)
            ->where('member_id', $member['id'])
            ->get()->getRowArray();

        $totalBooksLent = array_sum(array_column($loans, 'quantity'));

        $lateLoans = array_filter($loans, static fn ($loan) => LoanModel::daysLate($loan['due_date']) > 0);

        // Create qr code if not exist
        if (!file_exists(MEMBERS_QR_CODE_PATH . $member['qr_code']) || empty($member['qr_code'])) {
            $qrCode = (new QRGenerator())->generateForMember($member);

            $this->memberModel->update($member['id'], ['qr_code' => $qrCode]);
            $member = $this->memberModel->where('uid', $uid)->first();
        }

        $data = [
            'member'            => $member,
            'totalBooksLent'    => $totalBooksLent,
            'loanCount'         => count($loans),
            'returnCount'       => $returnCount,
            'lateCount'         => count($lateLoans),
            'unpaidFines'       => (int) $fines['unpaid'],
            'paidFines'         => (int) $fines['paid'],
        ];

        return view('members/show', $data);
    }

    /**
     * Return a new resource object, with default properties
     *
     * @return mixed
     */
    public function new()
    {
        return view('members/create', [
            'validation' => \Config\Services::validation()
        ]);
    }

    /**
     * Create a new resource object, from "posted" parameters
     *
     * @return mixed
     */
    public function create()
    {
        if (!$this->validate([
            'first_name'    => 'required|alpha_numeric_punct|max_length[100]',
            'last_name'     => 'permit_empty|alpha_numeric_punct|max_length[100]',
            'email'         => 'required|valid_email|max_length[255]',
            'phone'         => 'required|alpha_numeric_punct|min_length[4]|max_length[20]',
            'address'       => 'required|string|min_length[5]|max_length[511]',
            'date_of_birth' => 'required|valid_date',
            'gender'        => 'required|alpha_numeric_punct',
        ])) {
            $data = [
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            return view('members/create', $data);
        }

        $uid = sha1(
            $this->request->getVar('first_name')
                . $this->request->getVar('email')
                . $this->request->getVar('phone')
                . rand(0, 1000)
                . md5($this->request->getVar('gender'))
        );

        $qrCode = (new QRGenerator())->generateForMember([
            'uid'        => $uid,
            'first_name' => $this->request->getVar('first_name'),
            'last_name'  => $this->request->getVar('last_name'),
        ]);

        if (!$this->memberModel->save([
            'uid'           => $uid,
            'first_name'    => $this->request->getVar('first_name'),
            'last_name'     => $this->request->getVar('last_name'),
            'email'         => $this->request->getVar('email'),
            'phone'         => $this->request->getVar('phone'),
            'address'       => $this->request->getVar('address'),
            'date_of_birth' => $this->request->getVar('date_of_birth'),
            'gender'        => $this->request->getVar('gender'),
            'qr_code'       => $qrCode
        ])) {
            $data = [
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            session()->setFlashdata(['msg' => 'Insert failed']);
            return view('members/create', $data);
        }

        session()->setFlashdata(['msg' => 'Insert new member successful']);
        return redirect()->to('admin/members');
    }

    /**
     * Return the editable properties of a resource object
     *
     * @return mixed
     */
    public function edit($uid = null)
    {
        $member = $this->memberModel->where('uid', $uid)->first();

        if (empty($member)) {
            throw new PageNotFoundException('Member not found');
        }

        $data = [
            'member'     => $member,
            'validation' => \Config\Services::validation(),
        ];

        return view('members/edit', $data);
    }

    /**
     * Add or update a model resource, from "posted" properties
     *
     * @return mixed
     */
    public function update($uid = null)
    {
        $member = $this->memberModel->where('uid', $uid)->first();

        if (empty($member)) {
            throw new PageNotFoundException('Member not found');
        }

        if (!$this->validate([
            'first_name'    => 'required|alpha_numeric_punct|max_length[100]',
            'last_name'     => 'permit_empty|alpha_numeric_punct|max_length[100]',
            'email'         => 'required|valid_email|max_length[255]',
            'phone'         => 'required|alpha_numeric_punct|min_length[4]|max_length[20]',
            'address'       => 'required|string|min_length[5]|max_length[511]',
            'date_of_birth' => 'required|valid_date',
            'gender'        => 'required|alpha_numeric_punct',
        ])) {
            $data = [
                'member'     => $member,
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            return view('members/edit', $data);
        }

        // UID tidak pernah berubah agar kartu QR yang sudah dicetak tetap berlaku.
        // Gambar QR hanya dibuat ulang bila nama pada labelnya berubah.
        $firstName = $this->request->getVar('first_name');
        $lastName = $this->request->getVar('last_name');
        $isNameChanged = $firstName != $member['first_name'] || $lastName != $member['last_name'];
        $qrCode = $member['qr_code'];

        if ($isNameChanged) {
            $qrCode = (new QRGenerator())->generateForMember([
                'uid'        => $member['uid'],
                'first_name' => $firstName,
                'last_name'  => $lastName,
            ]);
        }

        if (!$this->memberModel->save([
            'id'            => $member['id'],
            'first_name'    => $this->request->getVar('first_name'),
            'last_name'     => $this->request->getVar('last_name'),
            'email'         => $this->request->getVar('email'),
            'phone'         => $this->request->getVar('phone'),
            'address'       => $this->request->getVar('address'),
            'date_of_birth' => $this->request->getVar('date_of_birth'),
            'gender'        => $this->request->getVar('gender'),
            'qr_code'       => $qrCode
        ])) {
            $data = [
                'member'     => $member,
                'validation' => \Config\Services::validation(),
                'oldInput'   => $this->request->getVar(),
            ];

            session()->setFlashdata(['msg' => 'Insert failed']);
            return view('members/edit', $data);
        }

        if ($isNameChanged) {
            deleteMembersQRCode($member['qr_code']);
        }

        session()->setFlashdata(['msg' => 'Update member successful']);
        return redirect()->to('admin/members');
    }

    /**
     * Delete the designated resource object from the model
     *
     * @return mixed
     */
    public function delete($uid = null)
    {
        $member = $this->memberModel->where('uid', $uid)->first();

        if (empty($member)) {
            throw new PageNotFoundException('Member not found');
        }

        $activeLoans = $this->loanModel
            ->where('member_id', $member['id'])
            ->where('return_date', null)
            ->countAllResults();

        if ($activeLoans > 0) {
            session()->setFlashdata(['msg' => 'Member cannot be deleted while they still have active loans', 'error' => true]);
            return redirect()->back();
        }

        if (!$this->memberModel->delete($member['id'])) {
            session()->setFlashdata(['msg' => 'Failed to delete member', 'error' => true]);
            return redirect()->back();
        }

        deleteMembersQRCode($member['qr_code']);

        session()->setFlashdata(['msg' => 'Member deleted successfully']);
        return redirect()->to('admin/members');
    }
}
