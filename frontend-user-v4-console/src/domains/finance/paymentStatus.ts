import { t } from '@/locales';

export function epayTerminalPaymentMessage(gateway: string | undefined, tradeStatus: string | undefined) {
  if (gateway !== 'epay') return '';

  switch (tradeStatus) {
    case 'FAILED':
      return t('finance.messages.paymentAttemptFailed');
    case 'TRADE_CLOSED':
      return t('finance.messages.paymentAttemptClosed');
    case 'REFUNDED':
      return t('finance.messages.paymentAttemptRefunded');
    default:
      return '';
  }
}
