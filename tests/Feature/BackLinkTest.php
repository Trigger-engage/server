<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;

class BackLinkTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    public function test_the_dashboard_links_back_to_the_host_app_only_when_one_is_set(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($workspace, $key);

        $this->get('/app/broadcasts', $headers)->assertInertia(fn (Assert $page) => $page->where('backLink', null));

        config(['trigger-engage-server.back_link' => ['url' => '/admin', 'label' => 'admin panel']]);
        $this->get('/app/broadcasts', $headers)->assertInertia(fn (Assert $page) => $page
            ->where('backLink.url', '/admin')
            ->where('backLink.label', 'admin panel'));
    }
}
