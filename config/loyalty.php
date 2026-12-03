<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Loyalty Points
    |--------------------------------------------------------------------------
    |
    | Earned: points awarded for every £1 of the order total.
    | Redeemed: points required to get £1 off at checkout.
    |
    | Current model: £100 order earns 1000 points,
    | and 100 points = £1, i.e. 10% back. Registration gives 500 points (£5).
    |
    */

    'points_per_pound_earned'   => 10,
    'points_per_pound_redeemed' => 100,
    'registration_bonus'         => 500,
    'first_order_bonus'          => 500,
    'referral_signup_bonus'      => 50,
    'referral_first_order_bonus' => 100,
    'google_review_bonus'        => 100,

];
