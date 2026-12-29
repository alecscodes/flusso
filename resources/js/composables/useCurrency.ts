const currencySymbols: Record<string, string> = {
    USD: '$',
    EUR: '€',
    GBP: '£',
    JPY: '¥',
    CHF: 'CHF',
    CAD: 'C$',
    AUD: 'A$',
    CNY: '¥',
    INR: '₹',
    BRL: 'R$',
    MXN: 'MX$',
    PLN: 'zł',
    SEK: 'kr',
    NOK: 'kr',
    DKK: 'kr',
    CZK: 'Kč',
    HUF: 'Ft',
    RON: 'lei',
    BGN: 'лв',
    HRK: 'kn',
    RUB: '₽',
    TRY: '₺',
    ZAR: 'R',
    KRW: '₩',
    SGD: 'S$',
    HKD: 'HK$',
    NZD: 'NZ$',
    THB: '฿',
    PHP: '₱',
    IDR: 'Rp',
    MYR: 'RM',
    VND: '₫',
};

const supportedCurrencies = Object.keys(currencySymbols);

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
        return `${currencySymbols[currency] || currency}${numAmount.toFixed(2)}`;
    }
};

export function useCurrency() {
    return { formatCurrency, supportedCurrencies };
}
