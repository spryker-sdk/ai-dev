<?php

namespace Example\Zed\Gizmo\Communication\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

// Created by Symfony as a field of GizmoParentForm, not referenced anywhere else.
class GizmoDetailsForm extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('value', TextType::class);
    }
}
