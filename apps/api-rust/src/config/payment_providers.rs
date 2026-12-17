use laravel::config::Section;

#[derive(Clone, Section)]
pub struct PaymentProviders {
    #[env("STRIPE_SECRET")]
    pub stripe_secret: Option<String>,
    #[env("RAZORPAY_KEY")]
    pub razorpay_key: Option<String>,
    #[env("RAZORPAY_SECRET")]
    pub razorpay_secret: Option<String>,
    #[env("PAYSTACK_SECRET_KEY")]
    pub paystack_secret_key: Option<String>,
}
