<?php

namespace Example\Zed\Gizmo\Communication\Controller;

use Example\Zed\Gizmo\Communication\Form\GizmoParentForm;
use Spryker\Zed\Kernel\Communication\Controller\AbstractController;

class FormController extends AbstractController
{
    public function indexAction(): array
    {
        $this->getFactory()->getFormFactory()->create(GizmoParentForm::class);

        return [];
    }
}
