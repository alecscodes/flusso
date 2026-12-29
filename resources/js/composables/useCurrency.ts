const supportedCurrencies = [
    'USD',
    'EUR',
    'GBP',
    'JPY',
    'CHF',
    'CAD',
    'AUD',
    'CNY',
    'INR',
    'BRL',
    'MXN',
    'PLN',
    'SEK',
    'NOK',
    'DKK',
    'CZK',
    'HUF',
    'RON',
    'BGN',
    'HRK',
    'RUB',
    'TRY',
    'ZAR',
    'KRW',
    'SGD',
    'HKD',
    'NZD',
    'THB',
    'PHP',
    'IDR',
    'MYR',
    'VND',
];

const formatters = new Map<string, Intl.NumberFormat>();

/** Intl formatters are costly to build and money is formatted on every row: build each one once. */
const formatter = (currency: string): Intl.NumberFormat => {
    let format = formatters.get(currency);

    if (!format) {
        format = new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency,
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
        formatters.set(currency, format);
    }

    return format;
};

const formatCurrency = (
    amount: number | string,
    currency: string = 'EUR',
): string => {
    const numAmount = typeof amount === 'string' ? parseFloat(amount) : amount;

    try {
        return formatter(currency).format(numAmount);
    } catch {
        // Accounts opened before codes had to be three letters may have one Intl refuses.
        return `${currency} ${numAmount.toFixed(2)}`;
    }
};

export function useCurrency() {
    return { formatCurrency, supportedCurrencies };
}
