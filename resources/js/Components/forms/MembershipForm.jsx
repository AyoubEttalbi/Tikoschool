import React, { useEffect, useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { z } from "zod";
import { router, usePage } from "@inertiajs/react";
import {
    Book,
    Percent,
    UserCheck,
    CheckCircle,
    XCircle,
    Trash2,
} from "lucide-react";

// Define the Zod schema for form validation
const membershipSchema = z.object({
    teachers: z.record(
        z.object({
            teacherId: z
                .string()
                .min(1, { message: "Veuillez sélectionner un enseignant !" }),
        }),
    ),
});

const MembershipForm = ({
    type,
    data,
    offers = [],
    teachers = [],
    setOpen,
    studentId,
}) => {
    const [selectedOffer, setSelectedOffer] = useState(null);
    const [selectedSubjects, setSelectedSubjects] = useState([]);
    const [amounts, setAmounts] = useState({});
    const role = usePage().props.auth.user.role;
    // Initialize react-hook-form with Zod validation
    const {
        register,
        handleSubmit,
        setValue,
        watch,
        formState: { errors },
        reset,
    } = useForm({
        resolver: zodResolver(membershipSchema),
        defaultValues: {
            teachers: {},
        },
    });
    const teachersWatch = watch("teachers");

    // Once a membership has invoices its offer is fixed: each invoice keeps its
    // own offer, and the database refuses to edit an invoice whose offer no
    // longer matches the membership. Changing offer = delete + create new.
    // The server enforces the same rule.
    const offerLocked =
        type === "update" &&
        Array.isArray(data?.invoices) &&
        data.invoices.length > 0;

    // Initialize form values when editing
    // didInit: the effect below must run ONCE. Refs arrive async and parents
    // re-render with new array identities — a second run would reset() away the
    // user's picks or silently revert a deliberate offer switch.
    const didInit = React.useRef(false);
    useEffect(() => {
        if (didInit.current) {
            return;
        }
        if (type === "update" && data) {
            // The student page level-filters the offer list (right for CREATE),
            // so a membership on an old-level offer is never in it. Preload from
            // the membership's own offer data, which the backend always includes;
            // fall back to the list lookup for callers without it.
            // NOTE: the reconstructed offer intentionally carries only
            // id/offer_name/price/subjects/percentage — this form must not read
            // levelId or timestamps from it.
            const hasOwnOffer =
                Array.isArray(data.subjects) && data.subjects.length > 0;
            const offer = hasOwnOffer
                ? {
                      id: data.offer_id,
                      offer_name: data.offer_name,
                      price: data.price,
                      subjects: data.subjects,
                      percentage: data.percentage,
                  }
                : offers.find((o) => String(o.id) === String(data.offer_id));

            if (
                offer &&
                Array.isArray(offer.subjects) &&
                offer.subjects.length > 0
            ) {
                setSelectedOffer(offer);
                setSelectedSubjects(offer.subjects);
                setAmounts(calculateAmounts(offer));

                // Set initial values for teachers
                const teachersObj = {};
                // Map teachers either by explicit subject or by index fallback
                const teacherRows = Array.isArray(data.teachers)
                    ? data.teachers
                    : [];
                teacherRows.forEach((teacher, index) => {
                    const subjectKey = teacher.subject || offer.subjects?.[index];
                    if (subjectKey) {
                        teachersObj[subjectKey] = {
                            teacherId: String(teacher.teacherId ?? ""),
                        };
                    }
                });

                // Update form values
                reset({ teachers: teachersObj });
                didInit.current = true;
            }
        }
    }, [data, offers, type, reset]);

    // Whether the user picked a different offer than the membership's own.
    // Past that point the original teacher rows no longer apply: every row
    // must be picked deliberately, never carried across by index.
    const offerSwitched =
        type === "update" &&
        selectedOffer != null &&
        data?.offer_id != null &&
        String(selectedOffer.id) !== String(data.offer_id);

    // Handle offer selection change
    const handleOfferChange = (event) => {
        const offerId = parseInt(event.target.value);
        // Re-picking the current offer is a no-op — never wipe good picks.
        if (String(offerId) === String(selectedOffer?.id)) {
            return;
        }
        const offer = offers.find((o) => String(o.id) === String(offerId));
        if (offer) {
            setSelectedOffer(offer);
            setSelectedSubjects(offer.subjects);
            setAmounts(calculateAmounts(offer));
        } else {
            setSelectedOffer(null);
            setSelectedSubjects([]);
            setAmounts({});
        }
        // New subjects mean new rows: start empty so no stale teacher id can
        // leak into a subject it was never assigned to.
        reset({ teachers: {} });
    };

    // Calculate amounts based on offer percentage
    const calculateAmounts = (offer) => {
        const newAmounts = {};
        offer.subjects.forEach((subject) => {
            const percentage = offer?.percentage?.[subject] || 0;
            newAmounts[subject] = (offer.price * percentage) / 100;
        });
        return newAmounts;
    };

    // Filter teachers by subject
    const getTeachersForSubject = (subject) =>
        teachers.filter((t) => t.subjects?.includes(subject));

    // Handle form submission
    const onSubmit = (formData) => {
        if (!selectedOffer) {
            alert("Veuillez sélectionner une offre");
            return;
        }
        // A missing percentage map means corrupt offer data — never submit
        // confident-looking zeros. (Backend recomputes from DB rates, but the
        // user deserves a loud failure, not a quiet 0 DH row.)
        if (typeof selectedOffer.percentage !== "object" || selectedOffer.percentage === null) {
            alert("L'offre sélectionnée n'a pas de pourcentages valides. Contactez l'administrateur.");
            return;
        }

        // Prepare data differently based on form type
        let finalData;

        if (type === "create") {
            // For create, use the full structure with all fields
            finalData = {
                student_id: studentId,
                offer_id: selectedOffer.id,
                teachers: Object.keys(formData.teachers).map((subject) => ({
                    subject,
                    teacherId: formData.teachers[subject].teacherId,
                    percentage: selectedOffer.percentage?.[subject] ?? 0,
                    amount: amounts[subject] || 0,
                })),
            };
        } else if (type === "update") {
            // For update, use the structure from the data prop, but update teacherId values
            finalData = {
                student_id: studentId,
                offer_id: selectedOffer.id,
                teachers: selectedSubjects.map((subject) => {
                    return {
                        subject,
                        teacherId: formData.teachers[subject]?.teacherId,
                        percentage: selectedOffer.percentage?.[subject] ?? 0,
                        amount: amounts[subject] || 0,
                    };
                }),
            };
        }

        // Send API request based on form type
        if (type === "create") {
            router.post("/memberships", finalData, {
                onSuccess: () => setOpen(false),
                onError: (errors) => console.error("Create failed:", errors),
            });
        } else if (type === "update") {
            router.put(`/memberships/${data.id}`, finalData, {
                onSuccess: () => setOpen(false),
                onError: (errors) => console.error("Update failed:", errors),
            });
        }
    };

    // Handle membership deletion
    const handleDelete = () => {
        if (confirm("Êtes-vous sûr de vouloir supprimer cette adhésion ? Les factures des mois terminés sont conservées (les enseignants gardent leur argent). Une facture payée pour le mois en cours doit être supprimée d'abord.")) {
            router.delete(`/memberships/${data.id}`, {
                onSuccess: () => setOpen(false),
                onError: (errors) => console.error("Delete failed:", errors),
            });
        }
    };

    return (
        <form
            className="p-6 bg-white rounded-lg shadow-md border"
            onSubmit={handleSubmit(onSubmit)}
        >
            {/* Form Header */}
            <h1 className="text-2xl font-bold text-gray-800 mb-6 flex items-center gap-2">
                <Book className="w-6 h-6 text-blue-600" />
                {type === "create"
                    ? "Créer une nouvelle adhésion"
                    : "Mettre à jour l'adhésion"}
            </h1>
            {/* Offer Selection */}
            <div className="mb-6">
                <label className="block text-sm font-medium text-gray-600 mb-2">
                    Sélectionner une offre
                </label>
                <select
                    onChange={handleOfferChange}
                    className="w-full px-4 py-2 border rounded-md disabled:bg-gray-100 disabled:text-gray-600"
                    value={selectedOffer?.id || ""}
                    disabled={offerLocked}
                >
                    <option value="">Sélectionner une offre</option>
                    {selectedOffer != null &&
                        !offers.some((o) => String(o.id) === String(selectedOffer.id)) && (
                            <option
                                key={`current-${selectedOffer.id}`}
                                value={selectedOffer.id}
                                disabled
                            >{`${selectedOffer.offer_name} - ${selectedOffer.price} DH (offre actuelle)`}</option>
                        )}
                    {offers.map((offer) => (
                        <option
                            key={offer.id}
                            value={offer.id}
                        >{`${offer.offer_name} - ${offer.price} DH`}</option>
                    ))}
                </select>
                {offerLocked && (
                    <p className="mt-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-md px-3 py-2">
                        Cette adhésion a déjà des factures : seuls les
                        enseignants peuvent être modifiés. Pour changer
                        d'offre, supprimez l'adhésion puis créez-en une
                        nouvelle.
                    </p>
                )}
            </div>
            {/* Teacher Selection for Each Subject */}
            {selectedSubjects.length > 0 && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    {selectedSubjects.map((subject, idx) => {
                        // After an offer switch the original rows no longer apply —
                        // show empty selects so every pick is deliberate.
                        const defaultTeacher = offerSwitched
                            ? ""
                            : String(
                                  (
                                      data?.teachers?.find((t) => t.subject === subject)
                                          ?.teacherId ?? data?.teachers?.[idx]?.teacherId ?? ""
                                  ),
                              );
                        return (
                            <div
                                key={subject}
                                className="bg-gray-50 p-4 rounded-lg shadow-sm border"
                            >
                                <div className="flex items-center gap-2 mb-2">
                                    <UserCheck className="w-5 h-5 text-blue-600" />
                                    <span className="text-sm font-medium text-gray-700">
                                        {subject}
                                    </span>
                                </div>
                                <select
                                    {...register(
                                        `teachers.${subject}.teacherId`,
                                    )}
                                    className="w-full px-4 py-2 border rounded-md"
                                    value={
                                        teachersWatch?.[subject]?.teacherId ??
                                        defaultTeacher ??
                                        ""
                                    }
                                    onChange={(e) =>
                                        setValue(
                                            `teachers.${subject}.teacherId`,
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">Sélectionner un enseignant</option>
                                    {getTeachersForSubject(subject).map(
                                        (teacher) => (
                                            <option
                                                key={teacher.id}
                                                value={String(teacher.id)}
                                            >
                                                {teacher.first_name}{" "}
                                                {teacher.last_name}
                                            </option>
                                        ),
                                    )}
                                </select>
                                {role === "admin" && (
                                    <div className="flex justify-between mt-2 text-sm">
                                        <span className="flex items-center gap-1 text-gray-600">
                                            <Percent className="w-4 h-4 text-blue-600" />{" "}
                                            {selectedOffer?.percentage?.[
                                                subject
                                            ] || 0}
                                            %
                                        </span>
                                        <span className="flex items-center gap-1 text-gray-600">
                                            <CheckCircle className="w-4 h-4 text-blue-600" />{" "}
                                            {amounts[subject]?.toFixed(2) || 0}{" "}
                                            DH
                                        </span>
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            )}
            {/* Action Buttons */}
            {errors.teachers && (
                <p className="text-xs text-red-500 mt-2">
                    Veuillez sélectionner un enseignant pour chaque matière.
                </p>
            )}
            <div
                className={`flex flex-row ${type === "create" ? "justify-center" : "justify-around"}`}
            >
                <button
                    type="submit"
                    disabled={
                        type !== "create"
                            ? selectedSubjects.length === 0 ||
                              selectedSubjects.some(
                                  (s) => !teachersWatch?.[s]?.teacherId,
                              )
                            : selectedSubjects.some(
                                  (s) => !teachersWatch?.[s]?.teacherId,
                              )
                    }
                    title="Sélectionnez un enseignant pour chaque matière"
                    className="mt-6 w-1/3 bg-blue-600 text-white py-3 rounded-md flex items-center justify-center gap-2 hover:bg-blue-700 transition-all disabled:opacity-50"
                >
                    {type === "create" ? (
                        <CheckCircle className="w-5 h-5" />
                    ) : (
                        <XCircle className="w-5 h-5" />
                    )}
                    {type === "create"
                        ? "Créer l'adhésion"
                        : "Mettre à jour l'adhésion"}
                </button>
                {type !== "create" && (
                    <button
                        type="button"
                        onClick={handleDelete}
                        className="mt-6 w-1/3 bg-red-600 text-white py-3 rounded-md flex items-center justify-center gap-2 hover:bg-red-700 transition-all"
                    >
                        <Trash2 className="w-5 h-5" /> Supprimer l'adhésion
                    </button>
                )}
            </div>
        </form>
    );
};

export default MembershipForm;
