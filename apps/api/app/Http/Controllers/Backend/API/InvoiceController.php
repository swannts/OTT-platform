<?php

namespace App\Http\Controllers\Backend\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\VerifiedPayment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\Request;
use Modules\Subscriptions\Models\Subscription;
use Modules\Subscriptions\Models\SubscriptionTransactions;
use Modules\Frontend\Models\PayPerView;

class InvoiceController extends Controller
{
    public function download(Request $request)
    {
        $data = Subscription::with('plan', 'subscription_transaction', 'user')
        ->find($request->id);

        if (!$data) {
            return ApiResponse::error('Subscription not found', 404);
        }
        if ((int) $data->user_id !== (int) auth()->id()) {
            return ApiResponse::error('Subscription not found', 404);
        }
        $pdf = PDF::loadView('frontend::components.partials.invoice', compact('data'))
            ->setOptions([
                'defaultFont' => 'Noto Sans',
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
            ]);

        $fileName = "invoices/invoice_{$data->id}.pdf";
        
        \Storage::disk('public')->put($fileName, $pdf->output());
        
        $invoiceUrl = \Storage::disk('public')->url($fileName);
        
        return ApiResponse::success(null, null, 200, ['invoice_url' => $invoiceUrl]);
    }

    public function downloadPaymentInvoice(Request $request, int $paymentId)
    {
        $payment = VerifiedPayment::query()->whereKey($paymentId)->where('user_id', auth()->id())
            ->where('purchase_type', 'subscription')->whereNotNull('fulfilled_at')->first();
        if (! $payment || $payment->fulfillment_type !== 'subscription') {
            return ApiResponse::error('Subscription payment not found', 404);
        }

        $data = Subscription::query()->with(['plan', 'user'])
            ->where('user_id', auth()->id())->find($payment->fulfillment_id);
        $transaction = SubscriptionTransactions::query()->where('user_id', auth()->id())
            ->where('transaction_id', $payment->provider_reference)->where('payment_type', $payment->gateway)->first();
        if (! $data || ! $transaction) {
            return ApiResponse::error('Subscription invoice record not found', 404);
        }
        $data->setRelation('subscription_transaction', $transaction);

        $pdf = Pdf::loadView('frontend::components.partials.invoice', compact('data'))
            ->setOptions(['defaultFont' => 'Noto Sans', 'isHtml5ParserEnabled' => true, 'isRemoteEnabled' => false]);
        $fileName = 'invoices/invoice_payment_'.$payment->id.'.pdf';
        Storage::disk('public')->put($fileName, $pdf->output());

        return ApiResponse::success(null, null, 200, ['invoice_url' => Storage::disk('public')->url($fileName)]);
    }

    public function downloadPayPerViewInvoice(Request $request)
    {
        $ppv = PayPerView::where('user_id', auth()->id())
            ->with(['movie', 'episode', 'video', 'user', 'PayperviewTransaction'])
            ->find($request->id);

        if (!$ppv) {
            return ApiResponse::error('Pay-per-view purchase not found', 404);
        }

        $pdf = PDF::loadView('frontend::components.partials.pay-per-view', ['ppv' => $ppv])
            ->setOptions([
                'defaultFont' => 'Noto Sans',
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
            ]);

        $fileName = "invoices/ppv_invoice_{$ppv->id}.pdf";
        Storage::disk('public')->put($fileName, $pdf->output());

        $invoiceUrl = Storage::disk('public')->url($fileName);

        return ApiResponse::success(null, null, 200, ['invoice_url' => $invoiceUrl]);
    }
}
