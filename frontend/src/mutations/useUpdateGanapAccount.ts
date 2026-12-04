import {useMutation, useQueryClient} from "@tanstack/react-query";
import {GanapAccountPayload, IdParam} from "../types.ts";
import {organizerGanapClient} from "../api/organizer-ganap.client.ts";
import {GET_GANAP_ACCOUNT_QUERY_KEY} from "../queries/useGetGanapAccount.ts";

export const useUpdateGanapAccount = () => {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({organizerId, payload}: {organizerId: IdParam, payload: GanapAccountPayload}) =>
            organizerGanapClient.updateAccount(organizerId, payload),
        onSuccess: (data, variables) => {
            queryClient.setQueryData([GET_GANAP_ACCOUNT_QUERY_KEY, variables.organizerId], data);
        },
    });
}
