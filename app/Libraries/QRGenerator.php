<?php

namespace App\Libraries;

use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Label\Font\Font;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Label\Label;
use Endroid\QrCode\Logo\Logo;
use Endroid\QrCode\RoundBlockSizeMode\RoundBlockSizeModeMargin;
use Endroid\QrCode\Writer\PngWriter;

class QRGenerator
{
    protected QrCode $qrCode;
    protected PngWriter $writer;
    protected Logo $logo;
    protected Label $label;

    public function __construct(
        Color $foregroundColor = new Color(10, 15, 30),
        Color $backgroundColor = new Color(255, 255, 255),
        Color $textColor = new Color(10, 15, 30)
    ) {
        $this->writer = new PngWriter();

        $this->logo = Logo::create('')->setResizeToWidth(75);

        $this->label = Label::create('')->setTextColor($textColor);

        $this->qrCode = QrCode::create('')
            ->setEncoding(new Encoding('UTF-8'))
            ->setErrorCorrectionLevel(new ErrorCorrectionLevelHigh())
            ->setSize(300)
            ->setMargin(10)
            ->setRoundBlockSizeMode(new RoundBlockSizeModeMargin())
            ->setForegroundColor($foregroundColor)
            ->setBackgroundColor($backgroundColor);
    }

    public function generateQRCode(
        string $data,
        string $labelText = null,
        string $dir = QR_CODES_PATH,
        string $filename = 'My QR Code',
        string $logoPath = null
    ) {
        if (!file_exists($dir)) mkdir($dir);

        $filename = url_title(substr($filename, 0, 16), lowercase: true) . '_'
            . substr(sha1($filename . rand(0, 1000)), 19, 5) . '_'
            . time() . '.png';

        // Save it to a file
        $this->writer
            ->write(
                qrCode: $this->qrCode->setData($data),
                label: $labelText ? $this->label->setText($labelText) : null,
                logo: $logoPath ? $this->logo->setPath($logoPath) : null
            )
            ->saveToFile(path: $dir . $filename);

        return $filename;
    }

    /**
     * @param array $member Berisi first_name dan last_name
     */
    public function generateForLoan(string $loanUid, array $member, string $bookTitle): string
    {
        $label = mb_substr($this->fullName($member), 0, 12) . '_' . mb_substr($bookTitle, 0, 12);

        return $this->generateQRCode($loanUid, labelText: $label, dir: LOANS_QR_CODE_PATH, filename: $label);
    }

    public function generateForMember(array $member): string
    {
        $label = $this->fullName($member);

        return $this->generateQRCode($member['uid'], labelText: $label, dir: MEMBERS_QR_CODE_PATH, filename: $label);
    }

    private function fullName(array $member): string
    {
        return $member['first_name'] . (! empty($member['last_name']) ? ' ' . $member['last_name'] : '');
    }
}
