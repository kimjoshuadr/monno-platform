import React, {useCallback, useMemo, useState} from "react";
import {useNavigate, useParams} from "react-router";
import {useGetEventPublic} from "../../../../queries/useGetEventPublic.ts";
import {CheckoutContent} from "../../../layouts/Checkout/CheckoutContent";
import {CheckoutStepTitle} from "../../../layouts/Checkout/CheckoutStepTitle";
import {StripePaymentMethod} from "./PaymentMethods/Stripe";
import {OfflinePaymentMethod} from "./PaymentMethods/Offline";
import {PayRamPaymentMethod} from "./PaymentMethods/PayRam";
import {GanapPaymentMethod} from "./PaymentMethods/Ganap";
import {Event} from "../../../../types.ts";
import {Button, Group, Text} from "@mantine/core";
import {IconBuildingBank, IconCurrencyBitcoin, IconLock, IconQrcode, IconWallet} from "@tabler/icons-react";
import {formatCurrency} from "../../../../utilites/currency.ts";
import {t, Trans} from "@lingui/macro";
import {useGetOrderPublic} from "../../../../queries/useGetOrderPublic.ts";
import {
    useTransitionOrderToOfflinePaymentPublic
} from "../../../../mutations/useTransitionOrderToOfflinePaymentPublic.ts";
import {Card} from "../../../common/Card";
import {InlineOrderSummary} from "../../../common/InlineOrderSummary";
import {showError} from "../../../../utilites/notifications.tsx";
import {getConfig} from "../../../../utilites/config.ts";
import {resolvePaymentProviders, STRIPE_ENABLED} from "../../../../utilites/paymentProviders.ts";
import {canUseGanap} from "../../../../utilites/ganap.ts";
import classes from "./Payment.module.scss";
import {trackEvent, AnalyticsEvents} from "../../../../utilites/analytics.ts";

type PaymentMethod = 'STRIPE' | 'PAYRAM' | 'GANAP' | 'OFFLINE';
type PaymentSubmitHandler = () => Promise<void>;

const Payment = () => {
    const navigate = useNavigate();
    const {eventId, orderShortId} = useParams();
    const {data: event, isFetched: isEventFetched} = useGetEventPublic(eventId);
    const {data: order, isFetched: isOrderFetched} = useGetOrderPublic(eventId, orderShortId, ['event']);
    const isLoading = !isOrderFetched;
    const checkoutEvent = order?.event || event;
    const [isPaymentLoading, setIsPaymentLoading] = useState(false);
    const [activePaymentMethod, setActivePaymentMethod] = useState<PaymentMethod | null>(null);
    const [submitHandlers, setSubmitHandlers] = useState<Partial<Record<PaymentMethod, PaymentSubmitHandler>>>({});
    const transitionOrderToOfflinePaymentMutation = useTransitionOrderToOfflinePaymentPublic();

    const paymentProviders = resolvePaymentProviders(event?.settings?.payment_providers);
    const isStripeEnabled = STRIPE_ENABLED && paymentProviders.includes('STRIPE');
    const isPayRamEnabled = paymentProviders.includes('PAYRAM');
    const isGanapEnabled = paymentProviders.includes('GANAP') && canUseGanap(order);
    const isOfflineEnabled = paymentProviders.includes('OFFLINE');

    const availablePaymentMethods = [
        isStripeEnabled && 'STRIPE',
        isPayRamEnabled && 'PAYRAM',
        isGanapEnabled && 'GANAP',
        isOfflineEnabled && 'OFFLINE',
    ].filter(Boolean) as PaymentMethod[];

    React.useEffect(() => {
        // Automatically set the first available payment method
        if (isStripeEnabled) {
            setActivePaymentMethod('STRIPE');
        } else if (isPayRamEnabled) {
            setActivePaymentMethod('PAYRAM');
        } else if (isGanapEnabled) {
            setActivePaymentMethod('GANAP');
        } else if (isOfflineEnabled) {
            setActivePaymentMethod('OFFLINE');
        } else {
            setActivePaymentMethod(null); // No methods available
        }
    }, [isStripeEnabled, isPayRamEnabled, isGanapEnabled, isOfflineEnabled]);

    React.useEffect(() => {
        // Scroll to top when payment page loads
        window?.scrollTo(0, 0);
    }, []);

    const registerSubmitHandler = useCallback(
        (provider: PaymentMethod) => (submitHandler: () => PaymentSubmitHandler) => {
            setSubmitHandlers((handlers) => ({...handlers, [provider]: submitHandler()}));
        },
        [],
    );

    const setStripeSubmitHandler = useMemo(() => registerSubmitHandler('STRIPE'), [registerSubmitHandler]);
    const setPayRamSubmitHandler = useMemo(() => registerSubmitHandler('PAYRAM'), [registerSubmitHandler]);
    const setGanapSubmitHandler = useMemo(() => registerSubmitHandler('GANAP'), [registerSubmitHandler]);

    const handleParentSubmit = () => {
        const submitHandler = activePaymentMethod ? submitHandlers[activePaymentMethod] : undefined;

        if (submitHandler) {
            setIsPaymentLoading(true);
            submitHandler().finally(() => setIsPaymentLoading(false));
        }
    };

    const handleSubmit = async () => {
        if (activePaymentMethod === 'STRIPE' || activePaymentMethod === 'PAYRAM' || activePaymentMethod === 'GANAP') {
            handleParentSubmit();
        } else if (activePaymentMethod === 'OFFLINE') {
            setIsPaymentLoading(true);

            await transitionOrderToOfflinePaymentMutation.mutateAsync({
                eventId,
                orderShortId
            }, {
                onSuccess: () => {
                    const totalCents = Math.round((order?.total_gross || 0) * 100);
                    trackEvent(AnalyticsEvents.PURCHASE_COMPLETED_OFFLINE, { value: totalCents });
                    navigate(`/checkout/${eventId}/${orderShortId}/summary`);
                },
                onError: (error: any) => {
                    setIsPaymentLoading(false);
                    showError(error.response?.data?.message || t`Offline payment failed. Please try again or contact the event organizer.`);
                }
            });
        }
    };

    if (!isStripeEnabled && !isPayRamEnabled && !isGanapEnabled && !isOfflineEnabled && isOrderFetched && isEventFetched) {
        return (
            <CheckoutContent>
                <Card>
                    {t`No payment methods are currently available. Please contact the event organizer for assistance.`}
                </Card>
            </CheckoutContent>
        );
    }

    return (
        <>
            <CheckoutContent>
                <CheckoutStepTitle title={t`Payment`} subtitle={t`Next: review your order`}/>

                {(checkoutEvent && order) && (
                    <InlineOrderSummary event={checkoutEvent} order={order} defaultExpanded={false}/>
                )}
                {isStripeEnabled && (
                    <div style={{display: activePaymentMethod === 'STRIPE' ? 'block' : 'none'}}>
                        <StripePaymentMethod enabled={true} setSubmitHandler={setStripeSubmitHandler}/>
                    </div>
                )}

                {isPayRamEnabled && (
                    <div style={{display: activePaymentMethod === 'PAYRAM' ? 'block' : 'none'}}>
                        <PayRamPaymentMethod enabled={true} setSubmitHandler={setPayRamSubmitHandler}/>
                    </div>
                )}

                {isGanapEnabled && (
                    <div style={{display: activePaymentMethod === 'GANAP' ? 'block' : 'none'}}>
                        <GanapPaymentMethod enabled={true} setSubmitHandler={setGanapSubmitHandler}/>
                    </div>
                )}

                {isOfflineEnabled && (
                    <div style={{display: activePaymentMethod === 'OFFLINE' ? 'block' : 'none'}}>
                        <OfflinePaymentMethod event={checkoutEvent as Event}/>
                    </div>
                )}

                {availablePaymentMethods.length > 1 && (
                    <div className={classes.paymentMethodSelector}>
                        <Text size="sm" c="dimmed" className={classes.paymentMethodLabel}>
                            {t`Payment method`}
                        </Text>
                        <div className={classes.paymentMethodTabs}>
                            {isStripeEnabled && (
                                <button
                                    type="button"
                                    className={`${classes.paymentMethodTab} ${activePaymentMethod === 'STRIPE' ? classes.active : ''}`}
                                    onClick={() => setActivePaymentMethod('STRIPE')}
                                >
                                    <IconWallet size={18}/>
                                    <span>{t`Online`}</span>
                                </button>
                            )}
                            {isPayRamEnabled && (
                                <button
                                    type="button"
                                    className={`${classes.paymentMethodTab} ${activePaymentMethod === 'PAYRAM' ? classes.active : ''}`}
                                    onClick={() => setActivePaymentMethod('PAYRAM')}
                                    data-testid="payram-payment-tab"
                                >
                                    <IconCurrencyBitcoin size={18}/>
                                    <span>{t`Crypto`}</span>
                                </button>
                            )}
                            {isGanapEnabled && (
                                <button
                                    type="button"
                                    className={`${classes.paymentMethodTab} ${activePaymentMethod === 'GANAP' ? classes.active : ''}`}
                                    onClick={() => setActivePaymentMethod('GANAP')}
                                    data-testid="ganap-payment-tab"
                                >
                                    <IconQrcode size={18}/>
                                    <span>{t`QR Ph`}</span>
                                </button>
                            )}
                            {isOfflineEnabled && (
                                <button
                                    type="button"
                                    className={`${classes.paymentMethodTab} ${activePaymentMethod === 'OFFLINE' ? classes.active : ''}`}
                                    onClick={() => setActivePaymentMethod('OFFLINE')}
                                    data-testid="offline-payment-tab"
                                >
                                    <IconBuildingBank size={18}/>
                                    <span>{t`Offline`}</span>
                                </button>
                            )}
                        </div>
                    </div>
                )}

                <div className={classes.checkoutActions}>
                    <Button
                        className={classes.continueButton}
                        loading={isLoading || isPaymentLoading}
                        onClick={handleSubmit}
                        data-testid={activePaymentMethod === 'OFFLINE' ? 'offline-payment-button'
                            : activePaymentMethod === 'PAYRAM' ? 'payram-payment-button'
                            : activePaymentMethod === 'GANAP' ? 'ganap-payment-button' : undefined}
                    >
                        {order?.is_payment_required ? (
                            <Group gap={8} wrap="nowrap">
                                <IconLock size={16}/>
                                <Text fw={600}>{t`Pay`} {formatCurrency(order.total_gross, order.currency)}</Text>
                            </Group>
                        ) : t`Complete Payment`}
                    </Button>
                    {getConfig('VITE_TOS_URL') && (
                        <p className={classes.tosNotice}>
                            <Trans>
                                By continuing, you agree to the{' '}
                                <a
                                    href={getConfig('VITE_TOS_URL', 'https://hi.events/terms-of-service') as string}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {getConfig('VITE_APP_NAME', 'monno')} Terms of Service
                                </a>
                            </Trans>
                        </p>
                    )}
                </div>
            </CheckoutContent>
        </>
    );
}

export default Payment;
