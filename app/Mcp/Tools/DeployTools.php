<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolGroup;
use App\Mcp\Tools\Deploy\ChangeSiteLogging;
use App\Mcp\Tools\Deploy\CheckDomain;
use App\Mcp\Tools\Deploy\DeployFromGit;
use App\Mcp\Tools\Deploy\DeployNewVersion;
use App\Mcp\Tools\Deploy\DeployTemplate;
use App\Mcp\Tools\Deploy\DetectRepository;
use App\Mcp\Tools\Deploy\GetApp;
use App\Mcp\Tools\Deploy\GetAppScaling;
use App\Mcp\Tools\Deploy\GetConnection;
use App\Mcp\Tools\Deploy\GetSiteTraffic;
use App\Mcp\Tools\Deploy\ListDeploys;
use App\Mcp\Tools\Deploy\ListSiteTraffic;
use App\Mcp\Tools\Deploy\ListTemplates;
use App\Mcp\Tools\Deploy\ProvisionElasticWorker;
use App\Mcp\Tools\Deploy\RedeployApp;
use App\Mcp\Tools\Deploy\RemoveElasticWorker;
use App\Mcp\Tools\Deploy\RollbackApp;
use App\Mcp\Tools\Deploy\SetAppDomain;
use App\Mcp\Tools\Deploy\SyncAppLoadBalancer;
use App\Mcp\Tools\Deploy\UpdateAppElasticScaling;
use App\Mcp\Tools\Deploy\UpdateAppLoadBalancer;
use App\Mcp\Tools\Deploy\UpdateAppScaling;
use App\Mcp\Tools\Deploy\UpdateAppSettings;
use App\Mcp\Tools\Deploy\UpdateSiteSettings;

final class DeployTools implements ToolGroup
{
    public static function tools(): array
    {
        return [
            ListTemplates::class,
            DetectRepository::class,
            DeployTemplate::class,
            DeployFromGit::class,
            ListDeploys::class,
            GetApp::class,
            GetConnection::class,
            ChangeSiteLogging::class,
            GetSiteTraffic::class,
            ListSiteTraffic::class,
            DeployNewVersion::class,
            RedeployApp::class,
            RollbackApp::class,
            SetAppDomain::class,
            UpdateAppSettings::class,
            UpdateSiteSettings::class,
            GetAppScaling::class,
            UpdateAppScaling::class,
            UpdateAppLoadBalancer::class,
            SyncAppLoadBalancer::class,
            UpdateAppElasticScaling::class,
            ProvisionElasticWorker::class,
            RemoveElasticWorker::class,
            CheckDomain::class,
        ];
    }
}
