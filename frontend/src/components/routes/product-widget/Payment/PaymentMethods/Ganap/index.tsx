import {useEffect, useRef, useState} from "react";
import {useNavigate, useParams} from "react-router";
import {t} from "@lingui/macro";
import {Alert, Button, Group, Skeleton, Stack, Text} from "@mantine/core";
import {IconAlertCircle, IconClock, IconExternalLink} from "@tabler/icons-react";
import QRCode from "react-qr-code";
import {Card} from "../../../../../common/Card";
import {useCreateGanapPaymentPublic} from "../../../../../../mutations/useCreateGanapPaymentPublic.ts";
import {usePollGetOrderPublic} from "../../../../../../queries/usePollGetOrderPublic.ts";
import {eventCheckoutPath} from "../../../../../../utilites/urlHelper.ts";
import {
    GANAP_PAYMENT_WINDOW_MS,
    GANAP_POLL_INTERVAL_MS,
    isGanapQrKind,
} from "../../../../../../utilites/ganap.ts";
import {GanapPaymentSession} from "../../../../../../types.ts";
import classes from "./Ganap.module.scss";

// The marks buyers recognise; any QR Ph app works, these are the common ones.
const QR_PH_APPS = [
    {name: 'GCash', file: 'gcash.svg'},
    {name: 'Maya', file: 'maya.svg'},
    {name: 'BPI', file: 'bpi.svg'},
    {name: 'BDO', file: 'bdo.svg'},
    {name: 'UnionBank', file: 'unionbank.svg'},
];

type ApiErrorResponse = {
    response?: {data?: {message?: string}};
};

interface GanapPaymentMethodProps {
    enabled: boolean;
    setSubmitHandler: (submitHandler: () => () => Promise<void>) => void;
}

export const GanapPaymentMethod = ({enabled, setSubmitHandler}: GanapPaymentMethodProps) => {
    const {eventId, orderShortId} = useParams();
    const navigate = useNavigate();
    const createPayment = useCreateGanapPaymentPublic();

    const [payment, setPayment] = useState<GanapPaymentSession | null>(null);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [expiresAt, setExpiresAt] = useState<number | null>(null);
    const [isExpired, setIsExpired] = useState(false);

    const startPayment = async () => {
        setErrorMessage(null);
        setExpiresAt(null);
        setIsExpired(false);

        try {
            const session = await createPayment.mutateAsync({eventId, orderShortId});

            if (!isGanapQrKind(session.redirect_kind)) {
                window.location.href = session.redirect_value;
                return;
            }

            setPayment(session);
            setExpiresAt(Date.now() + GANAP_PAYMENT_WINDOW_MS);
        } catch (error) {
            const message = (error as ApiErrorResponse)?.response?.data?.message;

            setPayment(null);
            setErrorMessage(
                message
                ?? t`Ganap checkout could not be started. Please try again or pick another payment method.`,
            );
        }
    };

    const startPaymentRef = useRef(startPayment);
    startPaymentRef.current = startPayment;

    useEffect(() => {
        setSubmitHandler(() => () => startPaymentRef.current());
    }, [setSubmitHandler]);

    useEffect(() => {
        if (!expiresAt) {
            return;
        }

        const remaining = expiresAt - Date.now();
        if (remaining <= 0) {
            setIsExpired(true);
            return;
        }

        const timer = window.setTimeout(() => setIsExpired(true), remaining);
        return () => window.clearTimeout(timer);
    }, [expiresAt]);

    const isQrPayment = !!payment && isGanapQrKind(payment.redirect_kind);
    const {data: order} = usePollGetOrderPublic(
        eventId,
        orderShortId,
        isQrPayment && !isExpired,
        [],
        GANAP_POLL_INTERVAL_MS,
    );

    useEffect(() => {
        if (order?.status === 'COMPLETED') {
            navigate(eventCheckoutPath(eventId, orderShortId, 'summary'));
        }
    }, [order?.status, eventId, orderShortId, navigate]);

    if (!enabled) {
        return (
            <Card>
                <Text>{t`Ganap payments are not available for this event.`}</Text>
            </Card>
        );
    }

    return (
        <Card>
            <Stack gap="md">
                {errorMessage && (
                    <Alert color="red" icon={<IconAlertCircle size={16}/>} title={t`Payment unavailable`}>
                        {errorMessage}
                    </Alert>
                )}

                {!errorMessage && isExpired && (
                    <Alert color="orange" icon={<IconClock size={16}/>} title={t`QR code expired`}>
                        <Stack gap="sm">
                            <Text size="sm">
                                {t`This QR Ph code has expired. Ganap only holds a code for 10 minutes.`}
                            </Text>
                            <Button
                                variant="light"
                                size="xs"
                                onClick={() => void startPaymentRef.current()}
                                data-testid="ganap-payment-retry-button"
                            >
                                {t`Try again`}
                            </Button>
                        </Stack>
                    </Alert>
                )}

                {!errorMessage && !isExpired && isQrPayment && payment && (
                    <Stack gap="md" align="center">
                        <div style={{textAlign: 'center'}}>
                            <Text fw={600} mb={4}>{t`Scan to pay`}</Text>
                            <Text size="sm" c="dimmed">{t`Open any QR Ph app and scan this code`}</Text>
                        </div>

                        <div className={classes.qrFrame}>
                            {payment.redirect_kind === 'qr_image'
                                ? <img src={payment.redirect_value} alt={t`QR Ph code`} width={220} height={220}/>
                                : (
                                    <>
                                        <QRCode
                                            value={payment.redirect_value}
                                            size={220}
                                            level="H"
                                            title={t`QR Ph code`}
                                        />
                                        <span className={classes.qrMark}>
                                            <img src="/images/payments/qrph.svg" alt="QR Ph"/>
                                        </span>
                                    </>
                                )}
                        </div>

                        <Stack gap={6} align="center">
                            <Text size="xs" c="dimmed">{t`Accepted by GCash, Maya and every QR Ph bank app`}</Text>
                            <div className={classes.apps}>
                                {QR_PH_APPS.map((app) => (
                                    <span className={classes.app} key={app.file}>
                                        <img src={`/images/payments/${app.file}`} alt={app.name}/>
                                    </span>
                                ))}
                            </div>
                        </Stack>

                        {payment.pay_url && (
                            <a href={payment.pay_url} target="_blank" rel="noopener noreferrer">
                                <Group gap={4} wrap="nowrap">
                                    {t`Open test payment page`}
                                    <IconExternalLink size={14}/>
                                </Group>
                            </a>
                        )}

                        <Text size="xs" c="dimmed">
                            {t`Your tickets are issued automatically as soon as the payment arrives. Keep this page open.`}
                        </Text>
                    </Stack>
                )}

                {!errorMessage && !isExpired && !isQrPayment && (
                    <div>
                        <Text fw={600} mb={4}>{t`Pay with GCash, Maya or QR Ph`}</Text>
                        <Text size="sm" c="dimmed">
                            {t`Press Pay and we'll show you a QR code to scan with GCash, Maya or your bank app.`}
                        </Text>
                        {createPayment.isPending && <Skeleton height={48} mt="sm"/>}
                    </div>
                )}
            </Stack>
        </Card>
    );
}
