<?php

namespace Example\Zed\Gizmo\Communication\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;

// Adds two form types as fields: one as X::class, one as a class name string.
class GizmoParentForm extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('details', GizmoDetailsForm::class);
        $builder->add('label', 'Example\Zed\Gizmo\Communication\Form\GizmoLabelForm');
    }
}
