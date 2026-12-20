import {useMutation, useQueryClient} from "@tanstack/react-query";
import {IdParam} from "../types.ts";
import {organizerGanapClient} from "../api/organizer-ganap.client.ts";
import {GET_GANAP_ACCOUNT_QUERY_KEY} from "../queries/useGetGanapAccount.ts";

export const useRemoveGanapAccount = () => {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: ({organizerId}: {organizerId: IdParam}) =>
            organizerGanapClient.removeAccount(organizerId),
        onSuccess: (_, variables) => {
            queryClient.invalidateQueries({queryKey: [GET_GANAP_ACCOUNT_QUERY_KEY, variables.organizerId]});
        },
    });
}
