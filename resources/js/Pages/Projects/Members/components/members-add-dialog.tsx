import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { roleLabel } from '../members-methods';
import type { AvailableMember } from '../members-types';

type MembersAddDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    projectId: string;
    availableMembers: AvailableMember[];
    assignableRoles: string[];
};

/** Onboarding dialog: picks a workspace member and gives them a role. */
export function MembersAddDialog({
    open,
    onOpenChange,
    projectId,
    availableMembers,
    assignableRoles,
}: MembersAddDialogProps) {
    const { t } = useTranslation();

    const addForm = useForm({
        user_id: 0,
        role: 'member',
    });

    // The picked member for the onboarding dialog's trigger label —
    // SelectValue has no children to fall back on, and Base UI would
    // render the raw value (the user id) by itself.
    const selectedAddMember = availableMembers.find((member) => member.id === addForm.data.user_id);

    const submitAdd = (e: React.FormEvent) => {
        e.preventDefault();
        addForm.post(route('projects.members.store', projectId), {
            onSuccess: () => {
                onOpenChange(false);
                addForm.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Add member to project</DialogTitle>
                    <DialogDescription>
                        Select a workspace member to add to the project roster.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={submitAdd} className="grid gap-4">
                    <div className="grid gap-2">
                        <label className="text-sm font-medium" htmlFor="member-select">
                            Member
                        </label>
                        <Select
                            value={String(addForm.data.user_id || '')}
                            onValueChange={(value) => addForm.setData('user_id', Number(value))}
                        >
                            <SelectTrigger id="member-select">
                                <SelectValue>
                                    {selectedAddMember
                                        ? `${selectedAddMember.name} (${selectedAddMember.email})`
                                        : 'Select a member'}
                                </SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                {availableMembers.map((member) => (
                                    <SelectItem key={member.id} value={String(member.id)}>
                                        {member.name} ({member.email})
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {addForm.errors.user_id ? (
                            <p className="text-sm text-destructive">{addForm.errors.user_id}</p>
                        ) : null}
                    </div>
                    <div className="grid gap-2">
                        <label className="text-sm font-medium" htmlFor="role-select">
                            Role
                        </label>
                        <Select
                            value={addForm.data.role}
                            onValueChange={(value) => value && addForm.setData('role', value)}
                        >
                            <SelectTrigger id="role-select">
                                <SelectValue>{roleLabel(addForm.data.role, t)}</SelectValue>
                            </SelectTrigger>
                            <SelectContent>
                                {assignableRoles.map((role) => (
                                    <SelectItem key={role} value={role}>
                                        {roleLabel(role, t)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {addForm.errors.role ? (
                            <p className="text-sm text-destructive">{addForm.errors.role}</p>
                        ) : null}
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={addForm.processing || !addForm.data.user_id}>
                            <Plus aria-hidden />
                            Add member
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
