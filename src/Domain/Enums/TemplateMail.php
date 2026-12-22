<?php

namespace PS\Webservice\Domain\Enums;

enum TemplateMail: string
{
    case SIGNUP = 'account';
    case RESET_PASSWORD = 'password_query';
    case PASSWORD_UPDATED = 'password';
    case PREMIUM_SIGNUP = 'premium_account';
    case SIGNUP_SELLER = 'account_seller';
    case ABBANDONED_CART = 'abandoned_cart';
    case SUBSCRIPTION_CONFIRMATION = 'subscription_confirmation';
    case REVIEW_REQUEST = 'review_request';
    case ORDER_DELAY = 'order_delay';
    case WEEKLY_SELLER_FINANCIAL_SUMMARY = 'weekly_seller_financial_summary';
    case SELLER_SALE = 'seller_sale';
    case STRIPE_BANK_TRANSFER = 'stripe_bank_transfer';
}
