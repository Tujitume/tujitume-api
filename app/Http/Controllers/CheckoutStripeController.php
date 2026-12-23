<?php

namespace App\Http\Controllers;

use App\Models\Auth\User;
use App\Models\Business\AcceptedBids;
use App\Models\Business\BusinessBids;
use App\Models\Business\Conversation;
use App\Models\Business\Listing;
use App\Models\Capital\CapitalMilestone;
use App\Models\Capital\CapitalOffer;
use App\Models\Capital\StartupPitches;
use App\Models\Finance\StripePayments;
use App\Models\Finance\Transactions;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\Milestones\Milestones;
use App\Models\Services\ServiceBookingMilestone;
use App\Service\Services\ServiceBookingFlow;
use App\Models\Services\ServiceMessages;
use App\Service\Balance\BalanceService;
use App\Service\Misc\ErrorLogService;
use Hash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Session;
use Stripe\StripeClient;
use Stripe\Webhook;


class CheckoutStripeController extends Controller
{
    public function __construct(StripeClient $client)
    {
        parent::__construct();

        $this->Client = $client;
        $this->balance = new BalanceService();
    }

    public function callback(Request $request, BalanceService $balance)
    {
        //Log::info('Stripe Callback Received:', $request->all());

        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $endpointSecret = config('services.stripe.webhook_secret');

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $endpointSecret);
            $payout = $event->data->object;

            switch ($event->type) {
                case 'payout.paid':
                    StripePayments::where('charge_id', $payout->id)->update([ 'status' => 'paid' ]);
                    Transactions::where('reference_id', $payout->id)->update([ 'status' => 'settled' ]);
                    break;

                case 'payout.failed':
                    $message = $payout->failure_message;
                    $amount = ($payout->amount)/100;
                    Transactions::where('reference_id', $payout->id)->update([ 'status' => 'failed' ]);
                    $payment = StripePayments::where('charge_id', $payout->id)->first();
                    if ($payment) {
                        $payment->update(['status' => 'failed']);
                        // Reverse User Balance
                        $balance->updateBalance($payment->user_id, $amount, 'lipr');

                        $text = 'Your latest withdraw via Stripe was failed and you were credited the amount back. Reason: '.$message;
                        $this->notification->create($payment->user_id, null, $text,'account', 'withdraw');
                    }
                    break;

                default:
                    Log::info('Received unknown event type: ' . $event->type);
            }

            return response()->json(['status' => 'success']);
        } catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            if (in_array($e->getCode(), [404, 422])) {
                return response()->json(['message' => $e->getMessage()], $e->getCode());
            }

            Log::error('Stripe Webhook error: ' . $e->getMessage());
            return response()->json(['error' => 'Something went wrong, please try again later.'], 500);
        }

    }


    public function UnlockListing(Request $request)
    {
        if( !Auth::check() ){
            return response()->json(['message' => 'Unauthorized!' ],401);
        }
        $user = Auth::user();
        try {
            $request->validate([
                'listing' => 'required|integer|exists:listings,id',
                'stripeToken'  => 'required|string',
            ]);

            $listing = Listing::findOrFail($request->listing);
            $owner = $listing->owner;

            if ($user->id === $listing->user_id) {
                return response()->json(['message' => 'You cannot unlock your own listing'], 403);
            }

            $amount= (float) $listing->investors_fee;
            $amountPayable = $this->checkoutCalculator->stripe($amount);
            try{
                $charge = $this->Client->charges->create ([
                    //"billing_address_collection": null,
                    "amount" => (int) round($amountPayable * 100), //100 * 100,
                    "currency" => 'USD',
                    "source" => $request->stripeToken,
                    "description" => "Business unlock fee."
                ]);
            }
            catch (\Stripe\Exception\ApiErrorException $e) {
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                if (in_array($e->getCode(), [404, 422])) {
                    return response()->json(['message' => $e->getMessage()], $e->getCode());
                }

                Log::error('Stripe charge failed', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Payment could not be processed by Stripe'], 500);
            }

            DB::beginTransaction();

            // L O G
            StripePayments::create([
                'user_id' => $user->id,
                'charge_id' => $charge->id,
                'amount' => $amountPayable,
                'status' => 'pending_transfer',
            ]);

            //Transaction
            $this->transaction->create(
                $user->id,'unlock_fee','stripe', $amountPayable, $charge->id
            );

            Conversation::firstOrCreate([
                'investor_id' => $user->id,
                'listing_id' => $listing->id,
            ], ['price' => $amount]);


            DB::commit();

             //Split
             DB::beginTransaction();

             if($charge->id && $owner->connect_id && $owner->completed_onboarding)
             {
                 try {
                     $this->Client->transfers->create([
                         'amount'             => $amount * 100,
                         'currency'           => 'USD',
                         'source_transaction' => $charge->id,
                         'destination'        => $owner->connect_id,
                     ]);
                 } catch (\Stripe\Exception\ApiErrorException $e) {
                     ErrorLogService::report($e, [
                         'input' => request()->except(['password', 'token']),
                     ]);

                     Log::error('Stripe transfer failed', ['error' => $e->getMessage()]);
                     // don't fail whole flow — just log it / Admin Alert / Queue for retry
                 }
             }
             // D B
            $this->balance->updateBalance($owner->id, $amount, 'lipr');

             DB::commit();
             return response()->json(['status' => 200, 'message' => 'Payment Successful, redirecting...'], 200);

        }
        catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            if (in_array($e->getCode(), [404, 422])) {
                return response()->json(['message' => $e->getMessage()], $e->getCode());
            }

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }


    // S e r v i c e  P a y m e n t s
    public function PayServiceFee(Request $request)
    {
        if( !Auth::check() ){
            return response()->json(['message' => 'Unauthorized!' ],401);
        }
        $user = Auth::user();
        try {
            $request->validate([
                'milestone_id' => 'required|integer|exists:service_booking_milestones,id',
                'stripeToken'  => 'required|string',
            ]);

            $repMilestone = ServiceBookingMilestone::findOrFail($request->milestone_id);
            $service = $repMilestone->service;
            $owner = $service->owner;

            if (!$service || !$owner) {
                return response()->json(['message' => 'Service or owner not found'], 500);
            }

            if ($user->id === $service->user_id) {
                return response()->json(['message' => 'You cannot pay your own service fee'], 403);
            }

            if (!$repMilestone->booking) {
                return response()->json(['message' => 'Booking not found'], 500);
            }

            try {
                ServiceBookingFlow::assertPayable($repMilestone->booking, $user);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], in_array($e->getCode(), [403, 409], true) ? $e->getCode() : 422);
            }

            $amount = ServiceBookingFlow::amountDue($repMilestone->booking);
            $amountPayable = $this->checkoutCalculator->stripe($amount);
            try{
                $charge = $this->Client->charges->create ([
                    //"billing_address_collection": null,
                    "amount" => (int) round($amountPayable * 100), //100 * 100,
                    "currency" => 'USD',
                    "source" => $request->stripeToken,
                    "description" => "This is the service fee payment."
                ]);
            }
            catch (\Stripe\Exception\ApiErrorException $e) {
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Charge failed', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Payment could not be processed by Stripe'], 400);
            }

            // Paid once: the booking, its first milestone started and the transaction (ServiceBookingFlow)
            (new ServiceBookingFlow())->markPaid($repMilestone->booking, $user, 'stripe', $charge->id, (float) $amountPayable);

            StripePayments::create([ // L O G
                'user_id' => $user->id,
                'charge_id' => $charge->id,
                'amount' => $amountPayable,
                'status' => 'settled',
            ]);

            $text = 'Service '.$service->name.' is paid, milestone is ready to proceed.';
            $this->notification->create(
                $owner->id, $user->id, $text, '/', 'service'
            );

            $booking = $repMilestone->booking;

            // Asset/Project - Management - Service
            if($service->category == '0' || $service->category == 'project_management') {
                try{
                    $accepted_bid = AcceptedBids::select('business_id','owner_id','id')
                        ->where('id',$booking->business_bid_id)->first();

                    if (!$accepted_bid) {
                        return response()->json(['message' => 'Business bid not found'], 500);
                    }
                    $accepted_bid->update(['status' => 'manager_assigned', 'project_manager'=>$owner->id ]);
                    $b_owner = User::select('id','email')->where('id',$accepted_bid->owner_id)->first();

                    $investor_name = $user->first_name. ' '.$user->last_name;
                    $manager = $owner->first_name. ' '.$owner->last_name; // Manager == Service Owner

                    // N o t i f i c a t i o n
                    $text = 'Project Manager '.$manager.' has been assigned to help verify the equipment from the investor '.$investor_name;
                    $text2 = 'You been assigned to help verify the equipment from the investor '.$investor_name;

                    $this->notification->createWithBidId(
                        $b_owner->id, $owner->id, $accepted_bid->id, $text,
                        'verify_request_manager', 'business'
                    );

                    $this->notification->createWithBidId(
                        $owner->id, $b_owner->id, $accepted_bid->id,
                        $text2, '/', 'business'
                    );


                    //M. Assigned Alert, B_Owner
                    $info=['mail_to'=>'owner','manager_name'=>$manager, 'contact'=>$owner->email, 'investor_name' => $investor_name];
                    $mail1 = Mail::send('bids.owner_manager_alert', $info, function($msg) use ($b_owner){
                        $msg->to([$b_owner->email]);
                        $msg->subject('Project Manger Assigned!');
                    });

                    //M. Assigned Alert, S_Owner
                    $info=['mail_to'=>'manager', 'contact'=>$b_owner->email, 'investor_name' => $investor_name];
                    $mail1 = Mail::send('bids.owner_manager_alert', $info, function($msg) use ($owner){
                        $msg->to([$owner->email]);
                        $msg->subject('Project Manger Assigned!');
                    });
                }
                catch (\Exception $e){
                    ErrorLogService::report($e, [
                        'input' => request()->except(['password', 'token']),
                    ]);

                    Log::info('Asset-Management-Logic: '. $e->getMessage());
                }
            }
            //Asset/Project - Management Ends

            $infoOwner=[
                'amount'=>$service->price, 'business'=>$service->name,
                'note' => 'A message has also been sent to the client from you.',
                'customer'=>$user->first_name, 'id'=>$booking->id
            ];
            $infoCustomer=[
                'amount'=>$service->price, 'business'=>$service->name,
                'note' => 'A message has also been sent to your dashboard inbox from the Service Provider.',
                'customer'=>$user->first_name, 'id'=>$booking->id
            ];


             try{
                 Mail::send('milestoneS.milestone_mail', $infoOwner, function($msg) use ($owner){
                 $msg->to([$owner->email]);
                 $msg->subject('Service Payment Received');
                });

                 Mail::send('milestoneS.milestone_mail', $infoCustomer, function($msg) use ($user){
                     $msg->to([$user->email]);
                     $msg->subject('Service Payment Received');
                 });

                // M E S S A G E
                ServiceMessages::create([
                    'booker_id' => $user->id,
                    'service_id' => $service->id,
                    'service_owner_id' => $owner->id,
                    'msg' => 'Hi ' . $user->first_name. ', my name is ' . $owner->first_name .'. Thank you for booking my service, ' .$service->name. '. I\'m excited to work with you and will be in touch shortly with the next steps.',
                    'to_id' => $user->id,
                    'from_id' => $owner->id
                ]);
            } catch (\Exception $e) {
                 ErrorLogService::report($e, [
                     'input' => request()->except(['password', 'token']),
                 ]);

                Log::error('Mail send failed', ['error'=>$e->getMessage()]);
            }

            return response()->json([
                'message' =>  'Success',
                'service_id' => base64_encode(base64_encode($service->id)),
                ], 200);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            if (in_array($e->getCode(), [404, 422])) {
                return response()->json(['message' => $e->getMessage()], $e->getCode());
            }

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }

    // B I D S
    public function bidCommitPayment(Request $request)
    {
        if( !Auth::check() ){
            return response()->json(['message' => 'Unauthorized!' ],401);
        }
        $user = Auth::user();
        try {
            $request->validate([
                'listing' => 'required|integer|exists:listings,id',
                'amountOriginal' => 'required|numeric',
                'percent' => 'required|numeric',
                'stripeToken'  => 'required|string',
            ]);

            $listing = Listing::findOrFail($request->listing);
            $milestones = $listing->milestones()->orderBy('id')->get(); $mileActive = null;

            // Active incomplete milestone
            foreach ($milestones as $index => $milestone) {
                if ($milestone->progress_percentage < 100) {
                    // First incomplete milestone found
                    $mileActive = $milestone;
                    break;
                }
            }

            if (!$mileActive) {
                return response()->json(['message' => 'No active milestone found.'],400);
            }
            // Active Milestone Check Ends

            $owner = $listing->owner;

            if($listing->amount_collected >= $listing->investment_needed){
                return response()->json(['message' => 'Business is fully invested or all milestones completed..'], 400);
            }

            if ($user->id === $listing->user_id) {
                return response()->json(['message' => 'You cannot invest in your own listing'], 403);
            }

            $originalBidAmount= round($request->amountOriginal, 2);
            $partialAmount = $originalBidAmount * 0.25; // 25%
            //$amountPayable = round($partialAmount + ( $partialAmount* ($this->tujitume_fee/100) ),2);
            $amountPayable = $this->checkoutCalculator->stripe($partialAmount);

            try{
                $charge = $this->Client->charges->create ([
                    //"billing_address_collection": null,
                    "amount" => (int) round($amountPayable * 100), //100 * 100,
                    "currency" => 'USD',
                    "source" => $request->stripeToken,
                    "description" => "This is an investment payment."
                ]);
                Log::info('Stripe charge created, charge_id: '. $charge->id);
            }
            catch (\Stripe\Exception\ApiErrorException $e) {
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Stripe charge failed', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Payment could not be processed by Stripe'], 400);
            }

            $ms_id = $mileActive->id;

            $bid = BusinessBids::create([
                'date' => date('Y-m-d'),
                'investor_id' => $user->id,
                'ms_id' => $ms_id,
                'business_id' => $listing->id,
                'owner_id' => $owner->id,
                'type' => 'Monetary',
                'method' => 'stripe',
                'amount' => $originalBidAmount,
                'representation' => $request->percent,
                'stripe_charge_id' => $charge->id
            ]);

            $mileActive->increment('pending_collected', $originalBidAmount);

            DB::beginTransaction();
            try {
                // L O G
                StripePayments::create([
                    'user_id' => $user->id,
                    'charge_id' => $charge->id,
                    'amount' => $amountPayable,
                    'status' => 'settled',
                ]);

                //Transaction
                $this->transaction->create(
                    $user->id,'investment','stripe', $amountPayable, $charge->id
                );

                DB::commit();
            }
            catch (\Exception $e) {
                DB::rollBack();
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('DB write failed after Stripe payment', ['error'=>$e->getMessage()]);
                return response()->json(['message'=>'Payment succeeded, but data could not be saved. Contact support.'], 500);
            }

            //NotificationService
            $text = 'You have a new bid from '.$user->first_name.' '.$user->last_name;
            $this->notification->create(
                $listing->user_id, $user->id, $text, 'investment-bids', 'investor'
            );

            $total_bid_amount = $listing->bids()->sum('amount')
                + $listing->accepted_bids()->sum('amount')
                + $originalBidAmount; // Pending + Accepted + Current

            // M i l e s t o n e   F u l f i l l   C h e c k
            if($total_bid_amount >= $mileActive->amount && !$listing->threshold_met)
            {
                $listing->update(['threshold_met' => 1]);
                $info=[ 'business_name'=>$listing->name ];

                try{
                    Mail::send('bids.mile_fulfill', $info, function($msg) use ($owner){
                        $msg->to([$owner->email]);
                        $msg->subject('Fulfills a milestone.');
                    });
                }
                catch (\Exception $e){
                    ErrorLogService::report($e, [
                        'input' => request()->except(['password', 'token']),
                    ]);

                    Log::error('Mail to Owner send failed', ['error'=>$e->getMessage()]);
                }

                // NotificationService
                $text = 'A milestone for your business '.$listing->name.' can now be fulfilled. You can start reviewing/accepting bids as well.';
                $this->notification->create(
                    $owner->id, $user->id, $text, 'investment-bids', 'investor'
                );
            }

            // M a i l
            $info=[ 'business_name'=>$listing->name, 'bid_id'=>$bid->id, 'type' => 'Monetary' ];
            try{
                Mail::send('bids.under_review', $info, function($msg) use ($user){
                $msg->to([$user->email]);
                $msg->subject('Bid Under Review!');
                });
            }
            catch (\Exception $e){
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Mail to user send failed', ['error'=>$e->getMessage()]);
            }

            return response()->json([
                'status' => 200,
                'message' => 'Bid placed! you will get a notification if your bid is accepted, go to dashboard to view investments?'
            ], 200);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            if (in_array($e->getCode(), [404, 422])) {
                return response()->json(['message' => $e->getMessage()], $e->getCode());
            }

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }





    public function bidAwaitingPayment(Request $request){
        if( !Auth::check() ){
            return response()->json(['message' => 'Unauthorized!' ],401);
        }
        $user = Auth::user();
        try {
            $request->validate([
                'bid_id' => 'required|integer|exists:accepted_bids,id',
                'stripeToken'  => 'required|string',
            ]);

            $bid = AcceptedBids::findOrFail($request->bid_id);

            //Multi-split bid check
            $original_bid_id = $bid->bid_id; // BusinessBids table
            $multi_bids = AcceptedBids::where('bid_id',$original_bid_id)->get();
            $total_bid_amount = $multi_bids->sum('amount');
            $bids_count = $multi_bids->count();

            $listing = $bid->listing;
            $owner = $listing->owner;

            if ($bid->investor_id !== $user->id) {
                return response()->json(['message' => 'Unauthorized: This bid is not assigned to you.'], 403);
            }

            if ($user->id === $listing->user_id) {
                return response()->json(['message' => 'You cannot invest in your own listing'], 403);
            }

            if ($bid->status === 'confirmed') {
                return response()->json(['message' => 'This bid is already confirmed.'], 400);
            }

            if (!$listing || !$listing->owner) {
                return response()->json(['message' => 'Listing or owner not found'], 404);
            }

            $bidAmount = $bids_count > 1 ? ($total_bid_amount * 0.75) : ($bid->amount * 0.75); // 75%
            //$amountPayable = round($bidAmount + ( $bidAmount * ($this->tujitume_fee/100) ),2);
            $amountPayable = $this->checkoutCalculator->stripe($bidAmount);

            try{
                $charge = $this->Client->charges->create ([
                    //"billing_address_collection": null,
                    "amount" => (int) round($amountPayable * 100), //100 * 100,
                    "currency" => 'USD',
                    "source" => $request->stripeToken,
                    "description" => "This is an investment remaining payment."
//                ], [
//                    'idempotency_key' => 'bid_' . $bid->id . '_user_' . $user->id,
                ]);
                Log::info('Stripe charge created, charge_id: '. $charge->id);
            }
            catch (\Stripe\Exception\ApiErrorException $e) {
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Stripe charge failed', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Payment could not be processed by Stripe'], 400);
            }

            $stripe_charge_id = $bid->stripe_charge_id ? $bid->stripe_charge_id.','.$charge->id : $charge->id;

            if($bids_count > 1){
                AcceptedBids::where('bid_id', $original_bid_id)->update([
                    'status' => 'confirmed',
                    'paid_in_full' => true,
                    'stripe_charge_id' => $stripe_charge_id
                ]);
            }
            else{
                $bid->update([
                    'status' => 'confirmed',
                    'paid_in_full' => true,
                    'stripe_charge_id' => $stripe_charge_id
                ]);
            }


            // Transactions & Stripe Log
            try {
                $this->transaction->create(
                    $user->id,'investment_awaiting','stripe', $amountPayable, $charge->id
                );

                StripePayments::create([
                    'user_id' => $user->id,
                    'charge_id' => $charge->id,
                    'amount' => $amountPayable,
                    'status' => 'settled',
                ]);
            } catch (\Exception $e) {
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Transaction or StripePayments DB insert failed', [
                    'charge_id' => $charge->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $info=[
                'business_name'=>$listing->name, 'bid_id'=> base64_encode($bid->id), 'type' => $bid->type
            ];
            $data = [
                'investorName' => $bid->investor->first_name,
                'milestoneName' => $bid->milestone->title,
                'reviewUrl' => \App\Service\Notification\RecipientUrl::url('dashboard/milestones', $bid->investor),
            ];

            try{
                //Email & NotificationService

                // Pre release notify
                $text = 'Milestone '. $bid->milestone->title. ' is required Pre-release verification, please submit requirements.';
                $this->notification->create(
                    $bid->investor->id, null, $text, 'milestones', 'milestone'
                );
                // E m a i l
                $subject = ' Pre-release verification required';
                $mail_to = $bid->investor->email;

                $this->emailService->send($subject, 'milestone.pre_release.mprv_required', $data, $mail_to);
                // Pre release notify ENDS


                $text = 'Your bid to business '.$listing->name.' is confirmed!';
                $this->notification->create(
                    $user->id, $listing->user_id, $text, '/', 'business'
                );

                Mail::send('bids.accepted' , $info, function($msg) use ($user){
                    $msg->to([$user->email]);
                    $msg->subject('Bid Confirmed!');
                });
            }
            catch (\Exception $e){
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Mail/NotificationService failed', [
                    'bid_id' => $bid->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json(['message' => 'Bid Confirmed! Please goto dashboard or check email', 'status' => 200], 200);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            if (in_array($e->getCode(), [404, 422])) {
                return response()->json(['message' => $e->getMessage()], $e->getCode());
            }

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }


    public function rmepFundsCommit(Request $request)
    {
        if( !Auth::check() ){
            return response()->json(['message' => 'Unauthorized!' ],401);
        }
        $user = Auth::user();
        try {
            $request->validate([
                'listing' => 'required|integer|exists:listings,id',
                'percent' => 'nullable|numeric',
                'stripeToken'  => 'required|string',
            ]);

            $milestone_id = $request->listing;; // For RMEP, listing param is milestone id
            $milestone = Milestones::find($milestone_id);

            if(!$milestone){
                return response()->json(['message' => 'Milestone not found.'],400);
            }

            $listing = $milestone->listing;
            $owner = $listing->owner;

            $fundNeeded= round(($milestone->amount - $milestone->pending_collected), 2);
            $amountPayable = $this->checkoutCalculator->stripe($fundNeeded);

            try{
                $charge = $this->Client->charges->create ([
                    "amount" => (int) round($amountPayable*100), //100 * 100,
                    "currency" => 'USD',
                    "source" => $request->stripeToken,
                    "description" => "This is an RMEP investment payment."
                ]);
                Log::info('Stripe charge created, charge_id: '. $charge->id);
            }
            catch (\Stripe\Exception\ApiErrorException $e) {
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('Stripe charge failed', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Payment could not be processed by Stripe'], 400);
            }

            $bid = BusinessBids::create([
                'date' => date('Y-m-d'),
                'investor_id' => $user->id, //Owner fills gap
                'ms_id' => $milestone_id,
                'business_id' => $listing->id,
                'owner_id' => $owner->id,
                'type' => 'Monetary',
                'method' => 'stripe',
                'amount' => $fundNeeded,
                'representation' => 0,
                'stripe_charge_id' => $charge->id
            ]);

            $milestone->increment('pending_collected', $fundNeeded);

            DB::beginTransaction();
            try {
                // L O G
                StripePayments::create([
                    'user_id' => $user->id,
                    'charge_id' => $charge->id,
                    'amount' => $fundNeeded,
                    'status' => 'settled',
                ]);

                //Transaction
                $this->transaction->create(
                    $user->id,'investment','stripe', $fundNeeded, $charge->id
                );

                DB::commit();
            }
            catch (\Exception $e) {
                DB::rollBack();
                ErrorLogService::report($e, [
                    'input' => request()->except(['password', 'token']),
                ]);

                Log::error('DB write failed after Stripe payment', ['error'=>$e->getMessage()]);
                return response()->json(['message'=>'Payment succeeded, but data could not be saved. Contact support.'], 500);
            }


            $total_bid_amount = $listing->bids()->sum('amount')
                + $listing->accepted_bids()->sum('amount')
                + $fundNeeded; // Pending + Accepted + Current

            // M i l e s t o n e   F u l f i l l   C h e c k
            if($total_bid_amount >= $milestone->amount && !$listing->threshold_met)
            {
                $listing->update(['threshold_met' => 1]);
                $info=[ 'business_name'=>$listing->name ];

                try{
                    Mail::send('bids.mile_fulfill', $info, function($msg) use ($owner){
                        $msg->to([$owner->email]);
                        $msg->subject('Fulfills a milestone.');
                    });
                }
                catch (\Exception $e){
                    ErrorLogService::report($e, [
                        'input' => request()->except(['password', 'token']),
                    ]);

                    Log::error('Mail to Owner send failed', ['error'=>$e->getMessage()]);
                }

                // NotificationService
                $text = 'A milestone for your business '.$listing->name.' can now be fulfilled. You can start reviewing/accepting bids as well.';
                $this->notification->create(
                    $owner->id, $user->id, $text, 'investment-bids', 'investor'
                );
            }

            return response()->json([
                'status' => 200,
                'message' => 'Bid placed!'
            ], 200);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            if (in_array($e->getCode(), [404, 422])) {
                return response()->json(['message' => $e->getMessage()], $e->getCode());
            }

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }

    #  G R A N T   &   C A P I T A L   D I S B U R S E M E N T S
    public function programDisbursement(Request $request)
    {
        if( !Auth::check() ){
            return response()->json(['message' => 'Unauthorized!' ],401);
        }
        $user = Auth::user();

        try {
            $request->validate([
                'listing' => 'required|integer|exists:program_milestones,id',
                'percent' => 'numeric|min:0|max:100',
                'stripeToken'  => 'required|string',
            ]);

            $milestone = ProgramMilestone::findOrFail($request->listing);

            if ($milestone->status === 1){
                return response()->json(['message' => 'Payment already completed!'], 409);
            }

            // Phase 10C: a mentorship milestone moves no money
            if ($milestone->isMentorship()) {
                return response()->json(['message' => 'A mentorship milestone has no money to release.'], 422);
            }

            $pitch = ProgramApplication::with('program')->where('id',$milestone->app_id)->first();

            if (! \App\Service\Program\ProgramAccess::actsAsProgramOwner($user, $pitch)) {
                return response()->json(['message' => 'Forbidden!'], 403);
            }

            // Program expansion Phase 2 (Q-04): a card charge cannot wait for approvers, so it is refused while an
            // approval template covers this release (module off or no template: null, as before)
            $releaseAmount = (float) ($request->percent == 100 ? $pitch->total_amount_requested : $milestone->amount);
            if ($held = \App\Modules\Approvals\Adapters\FundingRelease::holdCardRelease($user, $milestone, $releaseAmount)) {
                return $held;
            }

            $emails = User::whereIn('id', [$pitch->user_id, $pitch->program_owner_id])
                ->pluck('email', 'id');
            $sme_email = $emails[$pitch->user_id];
            $program_owner_email = $emails[$pitch->program_owner_id];

            $connectIds = User::whereIn('id', [$pitch->user_id, $pitch->program_owner_id])
                ->pluck('connect_id', 'id');
            $sme_connect_id = $connectIds[$pitch->user_id];

            if(!$sme_connect_id){
                return response()->json(['message' => 'Business owner is not able to receive funds via stripe,
                 please try other payment methods.'], 422);
            }

            $amount = (float) $milestone->amount;
            $amountPayable = round($amount, 2);
            //round($amount + ( $amount* ($tujitume_fee/100) ),2); // 5%

//            if ($pitch->program->available_amount < $amount) {
//                return response()->json(['message' => 'Insufficient available funds.'], 400);
//            }

            //T r a n s f e r
            if($request->percent == 100){
                $amount = $pitch->total_amount_requested;
                $amountPayable = round($amount, 2);
                //round($amount + ($amount * ($tujitume_fee / 100)), 2); // 5%
            }

            //C h a r g e
            try{
                $charge = $this->Client->charges->create ([
                    //"billing_address_collection": null,
                    "amount" => (int) round($amountPayable*100), //100 * 100,
                    "currency" => 'USD',
                    "source" => $request->stripeToken,
                    "description" => "Milestone Release Funds."
                ], [
                    'idempotency_key' => 'release_'.$milestone->id.'_'.now()->timestamp
                ]);
            }
            catch (\Stripe\Exception\ApiErrorException $e) {
                StripePayments::create([
                    'user_id' => $user->id,
                    'charge_id' => $charge?->id ?? null,
                    'amount' => $amountPayable ?? 0,
                    'status' => 'failed',
                ]);
                Log::error('Stripe charge failed', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Payment could not be processed by Stripe'], 400);
            }

            //D a t a b a s e
            //if($request->percent == 100){
            $milestone->update([
                'status' => 'disbursing',
                'fund_released' => true,
            ]);


            DB::beginTransaction();
            try{
                Program::where('id', $pitch->program_id)->update([
                    'available_amount' => DB::raw("available_amount - {$amount}")
                ]);

                //Update User Wallet
                $this->balance->updateBalance($pitch->user_id, (float)$amount, 'lipr');
                DB::commit();
            }
            catch(\Exception $e){
                DB::rollBack();
                return response()->json(['message' => 'Payment succeeded but Balance/Program update failed. Admin notified.'], 500);
            }

            // Transactions & Stripe Log
            try {
                $this->transaction->create(
                    $user->id,'program_milestone','stripe', $amountPayable, $charge->id, $pitch->user_id
                );

                StripePayments::create([
                    'user_id' => $user->id,
                    'charge_id' => $charge->id,
                    'amount' => $amountPayable,
                    'status' => 'settled',
                ]);
            } catch (\Exception $e) {
                Log::error('Transaction or StripePayments DB insert failed', [
                    'charge_id' => $charge->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // T r a n s f e r / Queue if fails/ Amount Calculation
            $amountToTransfer = $this->checkoutCalculator->stripeGC($amount); // $(91.30 of 100)

            if($charge && $charge->id){
                $transfer = $this->Client->transfers->create ([
                    "amount" => $amountToTransfer*100, //100 * 100,
                    "currency" => 'USD',
                    "source_transaction" => $charge->id,
                    'destination' => $sme_connect_id
                ]);

                // Update Disbursement Record with transfer id if needed
            }

            // E M A I L  & NotificationService
            try{
                $text = $milestone->title.' fund for '.$pitch->program->program_title.' has been released.';
                $this->notification->create($pitch->user_id,$pitch->program->user_id,$text
                    ,'dashboard.entrepreneur.programsDealroom.detail::'.$pitch->id,'program');

                $info=[
                    'program'=>$pitch->program->program_title,
                    'amount'=>$milestone->amount,
                    'milestone_title' => $milestone->title
                ]; $recipients ['to'] = [$program_owner_email, $sme_email];

                Mail::send('opportunities.program_milestone', $info, function($msg) use ($recipients){
                    $msg->to($recipients ['to']);
                    $msg->subject(' Program Milestone Release');
                });
            }
            catch (\Exception $e){
                Log::error('Mail/NotificationService failed', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json(['message' => 'Fund Release Success.', 'status' =>200], 200);
        }
        catch (\Exception $e) {
            ErrorLogService::report($e, [
                'input' => request()->except(['password', 'token']),
            ]);

            return response()->json([
                'message' => 'Something went wrong, please try again later.'
            ], 500);
        }
    }

    /**
     * POST capital/capital-milestone {listing: capital milestone id, percent?: 100 = every unreleased milestone,
     * stripeToken}: the capital provider pays a tranche by card.
     * The entrepreneur gets the full amount (Stripe transfer to their connected account); the platform and Stripe fee
     * is charged to the provider on top (ISSUE-22). The release is recorded before the charge (CapitalRelease).
     */
    public function capitalDisbursement(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['message' => 'Unauthorized!'], 401);
        }

        $request->validate([
            'listing' => 'required|integer|exists:capital_milestones,id',
            'percent' => 'nullable|numeric|min:0|max:100',
            'stripeToken' => 'required|string',
        ]);

        $milestone = CapitalMilestone::findOrFail($request->listing);
        $all = (float) $request->input('percent', 0) === 100.0;
        if ($refusal = \App\Service\Capital\CapitalRelease::refusal($user, $milestone, $all)) {
            return response()->json(['message' => $refusal[0]], $refusal[1]);
        }

        $pitch = StartupPitches::with('capital_offer')->find($milestone->app_id);
        $smeConnectId = User::whereKey($pitch->user_id)->value('stripe_connect_id');
        if (! $smeConnectId || $smeConnectId === 'null') {
            return response()->json(['message' => 'The business owner cannot receive funds by Stripe yet, please use M-Pesa.'], 422);
        }

        $milestones = \App\Service\Capital\CapitalRelease::milestones($milestone, $all);
        $amount = \App\Service\Capital\CapitalRelease::amount($milestones);
        $fee = \App\Service\Capital\CapitalRelease::fee($amount, 'stripe');
        $amountPayable = round($amount + $fee, 2);
        $reference = 'capital_release_'.$milestone->id.'_'.Str::random(10);

        // 1. the record, before any money
        try {
            \App\Service\Capital\CapitalRelease::begin($milestones, $reference, $fee);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        // 2. the charge (on failure nothing is released)
        try {
            $charge = $this->Client->charges->create([
                'amount' => (int) round($amountPayable * 100),
                'currency' => 'USD',
                'source' => $request->stripeToken,
                'description' => 'Capital Milestone Release Funds.',
            ], ['idempotency_key' => $reference]);
        } catch (\Throwable $e) {
            \App\Service\Capital\CapitalRelease::fail($milestones);
            StripePayments::create(['user_id' => $user->id, 'charge_id' => 'failed_'.Str::random(20), 'amount' => $amountPayable, 'status' => 'failed', 'message' => 'Capital release charge failed']);
            Log::error('Stripe capital charge failed', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Payment could not be processed by Stripe'], 400);
        }
        CapitalMilestone::whereIn('id', $milestones->pluck('id'))->update(['release_reference' => $charge->id]);

        // 3. the release in one database transaction (the milestones stay "processing" with the charge id if it fails)
        try {
            \App\Service\Capital\CapitalRelease::complete($pitch, $milestones, 'stripe', $charge->id, $fee, function () use ($user, $charge, $amountPayable) {
                StripePayments::create(['user_id' => $user->id, 'charge_id' => $charge->id, 'amount' => $amountPayable, 'status' => 'settled', 'message' => 'Capital milestone release']);
            });
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['capital_release' => $milestones->pluck('id')->all(), 'charge_id' => $charge->id]);

            return response()->json(['message' => 'Payment received; the release is being finalised. Admin notified.'], 500);
        }

        // 4. the full amount to the entrepreneur
        $transferred = true;
        try {
            $this->Client->transfers->create([
                'amount' => (int) round($amount * 100),
                'currency' => 'USD',
                'source_transaction' => $charge->id,
                'destination' => $smeConnectId,
            ]);
        } catch (\Throwable $e) {
            $transferred = false;
            ErrorLogService::report($e, ['capital_transfer' => $milestones->pluck('id')->all(), 'charge_id' => $charge->id]);
        }

        \App\Service\Capital\CapitalRelease::notifyReleased($pitch, $milestones);

        return response()->json([
            'message' => 'Fund Release Success.', 'status' => 200, 'amount' => $amount, 'fee' => $fee, 'charged' => $amountPayable,
            'transfer' => $transferred ? 'sent' : 'pending',
        ], 200);
    }
}
