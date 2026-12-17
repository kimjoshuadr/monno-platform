import {useEffect} from "react";
import {t} from "@lingui/macro";
import {
    Alert,
    Badge,
    Button,
    Group,
    Loader,
    PasswordInput,
    Stack,
    Text,
    TextInput,
} from "@mantine/core";
import {IconAlertCircle, IconExternalLink} from "@tabler/icons-react";
import {useForm} from "@mantine/form";
import {Card} from "../../../../../common/Card";
import {HeadingWithDescription} from "../../../../../common/Card/CardHeading";
import {CopyButton} from "../../../../../common/CopyButton";
import {useFormErrorResponseHandler} from "../../../../../../hooks/useFormErrorResponseHandler.tsx";
import {useGetGanapAccount} from "../../../../../../queries/useGetGanapAccount.ts";
import {useUpdateGanapAccount} from "../../../../../../mutations/useUpdateGanapAccount.ts";
import {useRemoveGanapAccount} from "../../../../../../mutations/useRemoveGanapAccount.ts";
import {showSuccess} from "../../../../../../utilites/notifications.tsx";
import {confirmationDialog} from "../../../../../../utilites/confirmationDialog.tsx";
import {GANAP_DOCS_URL} from "../../../../../../utilites/ganap.ts";
import {GanapAccountPayload, IdParam} from "../../../../../../types.ts";

interface GanapSettingsProps {
    organizerId: IdParam;
}

interface GanapSettingsFormValues {
    checkout_project_uuid: string;
    checkout_secret: string;
    webhook_secret: string;
}

export const GanapSettings = ({organizerId}: GanapSettingsProps) => {
    const {data, isPending} = useGetGanapAccount(organizerId);
    const updateMutation = useUpdateGanapAccount();
    const removeMutation = useRemoveGanapAccount();
    const formErrorHandle = useFormErrorResponseHandler();

    const form = useForm<GanapSettingsFormValues>({
        initialValues: {
            checkout_project_uuid: '',
            checkout_secret: '',
            webhook_secret: '',
        },
        validate: {
            checkout_project_uuid: (value) => value.trim()
                ? null
                : t`Enter the checkout project UUID from Ganap`,
        },
    });

    useEffect(() => {
        if (!data) {
            return;
        }

        form.initialize({
            checkout_project_uuid: data.checkout_project_uuid ?? '',
            checkout_secret: '',
            webhook_secret: '',
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data]);

    const handleSubmit = (values: GanapSettingsFormValues) => {
        const payload: GanapAccountPayload = {
            checkout_project_uuid: values.checkout_project_uuid.trim(),
        };

        if (values.checkout_secret.trim()) {
            payload.checkout_secret = values.checkout_secret.trim();
        }

        if (values.webhook_secret.trim()) {
            payload.webhook_secret = values.webhook_secret.trim();
        }

        updateMutation.mutate({organizerId, payload}, {
            onSuccess: () => {
                form.setFieldValue('checkout_secret', '');
                form.setFieldValue('webhook_secret', '');
                showSuccess(t`Ganap settings saved.`);
            },
            onError: (error) => {
                formErrorHandle(form, error);
            },
        });
    };

    const handleRemove = () => {
        confirmationDialog(
            t`Remove this organizer's Ganap account? Buyers will no longer be able to pay with GCash, Maya or QR Ph until it is set up again.`,
            () => removeMutation.mutate({organizerId}, {
                onSuccess: () => {
                    showSuccess(t`Ganap account removed.`);
                },
            }),
            {confirm: t`Remove`, cancel: t`Keep`},
        );
    };

    const isBusy = updateMutation.isPending || removeMutation.isPending;

    return (
        <Card>
            <HeadingWithDescription
                heading={t`Ganap`}
                description={t`Accept GCash, Maya and QR Ph payments through your own Ganap project. Payments settle to your Ganap account.`}
            />

            <Stack gap="md" mt="sm">
                {isPending && <Loader size="sm"/>}

                {!isPending && (
                    <Group gap="xs">
                        <Badge color={data?.configured ? 'teal' : 'gray'} variant="light">
                            {data?.configured ? t`Connected` : t`Not configured`}
                        </Badge>
                        {!data?.configured && (
                            <Text size="xs" c="dimmed">
                                {t`Ganap stays hidden at checkout until the project UUID and both secrets are saved.`}
                            </Text>
                        )}
                    </Group>
                )}

                <form onSubmit={form.onSubmit(handleSubmit)}>
                    <fieldset disabled={isPending || isBusy} style={{border: 0, padding: 0, margin: 0}}>
                        <Stack gap="sm">
                            <TextInput
                                label={t`Checkout project UUID`}
                                description={t`The project UUID from your Ganap checkout project`}
                                placeholder="00000000-0000-0000-0000-000000000000"
                                {...form.getInputProps('checkout_project_uuid')}
                            />

                            <PasswordInput
                                label={t`Checkout secret`}
                                description={t`Signs the checkout requests we send to Ganap`}
                                placeholder={data?.has_checkout_secret ? t`•••• saved` : ''}
                                {...form.getInputProps('checkout_secret')}
                            />

                            <PasswordInput
                                label={t`Webhook secret`}
                                description={t`Verifies the payment notifications Ganap sends us`}
                                placeholder={data?.has_webhook_secret ? t`•••• saved` : ''}
                                {...form.getInputProps('webhook_secret')}
                            />

                            <TextInput
                                label={t`Webhook URL`}
                                description={t`Create a Webhook project in Ganap and paste this URL`}
                                value={data?.webhook_url ?? ''}
                                readOnly
                                rightSection={data?.webhook_url ? <CopyButton value={data.webhook_url}/> : null}
                            />

                            <Alert variant="light" color="blue" icon={<IconAlertCircle size={16}/>} p="xs">
                                <Text size="xs">
                                    {t`Leave a secret blank to keep the one already saved.`}
                                </Text>
                            </Alert>

                            <Group justify="space-between" mt="xs">
                                <a href={GANAP_DOCS_URL} target="_blank" rel="noopener noreferrer">
                                    <Group gap={4} wrap="nowrap">
                                        {t`Ganap documentation`}
                                        <IconExternalLink size={14}/>
                                    </Group>
                                </a>

                                <Group gap="xs">
                                    <Button
                                        variant="light"
                                        color="red"
                                        disabled={!data?.configured || isPending}
                                        loading={removeMutation.isPending}
                                        onClick={handleRemove}
                                    >
                                        {t`Remove`}
                                    </Button>
                                    <Button type="submit" loading={updateMutation.isPending}>
                                        {t`Save`}
                                    </Button>
                                </Group>
                            </Group>
                        </Stack>
                    </fieldset>
                </form>
            </Stack>
        </Card>
    );
};
