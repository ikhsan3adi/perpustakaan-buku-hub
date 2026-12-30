<?php

namespace App\Controllers\Dashboard;

use App\Models\BookModel;
use App\Models\CategoryModel;
use App\Models\FineModel;
use App\Models\LoanModel;
use App\Models\MemberModel;
use App\Models\RackModel;
use CodeIgniter\I18n\Time;
use CodeIgniter\Model;
use CodeIgniter\RESTful\ResourceController;

class DashboardController extends ResourceController
{
    protected BookModel $bookModel;
    protected RackModel $rackModel;
    protected CategoryModel $categoryModel;
    protected MemberModel $memberModel;
    protected LoanModel $loanModel;
    protected FineModel $fineModel;

    public function __construct()
    {
        $this->bookModel = new BookModel;
        $this->rackModel = new RackModel;
        $this->categoryModel = new CategoryModel;
        $this->memberModel = new MemberModel;
        $this->loanModel = new LoanModel;
        $this->fineModel = new FineModel;
    }

    public function index()
    {
        return redirect('admin/dashboard');
    }

    public function dashboard()
    {
        $data = array_merge(
            $this->getDataSummaries(),
            $this->getReports(),
            $this->getWeeklyOverview(),
            $this->getMonthlyFines(),
            $this->getTotalArrears(),
        );

        return view('dashboard/index', $data);
    }

    protected function getDataSummaries(): array
    {
        $stock = $this->bookModel
            ->selectSum('book_stock.quantity', 'total')
            ->join('book_stock', 'books.id = book_stock.book_id')
            ->first();

        return [
            'bookCount'      => $this->bookModel->countAllResults(),
            'totalBookStock' => (int) ($stock['total'] ?? 0),
            'rackCount'      => $this->rackModel->countAllResults(),
            'categoryCount'  => $this->categoryModel->countAllResults(),
            'memberCount'    => $this->memberModel->countAllResults(),
            'loanCount'      => $this->loanModel->countAllResults(),
        ];
    }

    protected function getReports(): array
    {
        $today = Time::today()->toDateString();

        return [
            'newMembersToday'     => $this->dailyCounts($this->memberModel, 'created_at', 1)[$today],
            'newLoansToday'       => $this->dailyCounts($this->loanModel, 'created_at', 1)[$today],
            'newBookReturnsToday' => $this->dailyCounts($this->loanModel, 'return_date', 1)[$today],
            'returnDueToday'      => $this->loanModel->where('due_date', $today)->countAllResults(),
        ];
    }

    protected function getWeeklyOverview(): array
    {
        $newMembers = $this->dailyCounts($this->memberModel, 'created_at', 7);

        return [
            'dateNow'                 => Time::now(locale: 'id'),
            'lastWeekDateStringRange' => array_map(static fn ($day) => date('j/m', strtotime($day)), array_keys($newMembers)),
            'newMembersOverview'      => array_values($newMembers),
            'loansOverview'           => array_values($this->dailyCounts($this->loanModel, 'created_at', 7)),
            'returnsOverview'         => array_values($this->dailyCounts($this->loanModel, 'return_date', 7)),
        ];
    }

    /**
     * Jumlah baris per hari selama $days hari terakhir, termasuk hari ini.
     *
     * @return array<string, int> Kunci berupa tanggal Y-m-d, hari kosong bernilai 0
     */
    private function dailyCounts(Model $model, string $column, int $days): array
    {
        $today = Time::today();
        $counts = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $counts[$today->subDays($i)->toDateString()] = 0;
        }

        $rows = $model
            ->select("DATE({$column}) AS day, COUNT(*) AS total", false)
            ->where("{$column} >=", $today->subDays($days - 1)->toDateTimeString())
            ->where("{$column} <", $today->addDays(1)->toDateTimeString())
            ->groupBy('day')
            ->findAll();

        foreach ($rows as $row) {
            $counts[$row['day']] = (int) $row['total'];
        }

        return $counts;
    }

    protected function getMonthlyFines(): array
    {
        // Hitung dari tanggal 1 agar tanggal 29-31 tidak melompati bulan.
        $thisMonth = Time::today(locale: 'id')->setDay(1);

        return [
            'fineIncomeLastMonth' => $this->fineIncome($thisMonth->subMonths(1)),
            'fineIncomeThisMonth' => $this->fineIncome($thisMonth),
        ];
    }

    private function fineIncome(Time $month): array
    {
        $row = $this->fineModel
            ->selectSum('amount_paid')
            ->where('created_at >=', $month->toDateTimeString())
            ->where('created_at <', $month->addMonths(1)->toDateTimeString())
            ->first();

        return [
            'value' => (int) ($row['amount_paid'] ?? 0),
            'month' => $month->toLocalizedString('MMMM Y'),
        ];
    }

    protected function getTotalArrears(): array
    {
        $summary = $this->fineModel
            ->select('SUM(GREATEST(CAST(fine_amount AS SIGNED) - COALESCE(amount_paid, 0), 0)) AS total, MIN(created_at) AS oldest', false)
            ->first();

        $arrears = [];
        $carry = 0;

        foreach ($this->fineModel->orderBy('created_at')->findAll(100) as $fine) {
            $carry += max(0, $fine['fine_amount'] - ($fine['amount_paid'] ?? 0));

            $arrears[] = [
                'arrear' => $carry,
                'date'   => Time::parse($fine['created_at'], locale: 'id')->toLocalizedString('d MMMM Y'),
            ];
        }

        return [
            'arrears'        => $arrears,
            'totalArrears'   => (int) ($summary['total'] ?? 0),
            'oldestFineDate' => Time::parse($summary['oldest'] ?? 'now', locale: 'id'),
        ];
    }
}
