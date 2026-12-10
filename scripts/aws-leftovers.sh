#!/usr/bin/env bash
#
# aws-leftovers.sh — what Cipi's `aws` and `serverless` commands may still
# hold on an AWS account, after a demo. READ-ONLY: it lists, never deletes.
#
#   ./scripts/aws-leftovers.sh eu-south-1        # the region of your Cipi server
#
# Run it from your laptop with credentials allowed to read EC2, Lambda,
# API Gateway, CloudFront, ACM, S3, SES, RDS, ElastiCache, SQS, IAM, SSM,
# CloudWatch Logs and the Resource Groups Tagging API (an admin profile:
# AWS_PROFILE=… works).
# It needs the AWS CLI v2 and jq. Exit code: 0 when nothing is left, 1 when
# something is, 2 when it cannot run.
#
# What Cipi creates is named cipi-* (functions, roles, users, buckets, APIs,
# security groups, CloudFront functions, RDS and ElastiCache instances and
# their snapshots), *-cipi-* (SQS queues), lives under /cipi/ (IAM paths,
# SSM parameters) or is tagged cipi:server=<instance id> (subnets, NAT
# gateway, Elastic IP, distribution, certificate, log groups).

set -uo pipefail

REGION="${1:-${AWS_REGION:-${AWS_DEFAULT_REGION:-}}}"
if [[ -z "$REGION" ]]; then
    echo "usage: $0 <region>   (the region of the Cipi server, e.g. eu-south-1)" >&2
    exit 2
fi
for bin in aws jq; do
    command -v "$bin" >/dev/null 2>&1 || { echo "$0: $bin is required" >&2; exit 2; }
done
if ! aws sts get-caller-identity --output json >/dev/null 2>&1; then
    echo "$0: no AWS credentials (aws sts get-caller-identity failed)" >&2
    exit 2
fi

LEFT=0
FAILED=$(mktemp)
trap 'rm -f "$FAILED"' EXIT

# q <region> <aws args…>: JSON on stdout, nothing when the call is refused
# (it runs in a subshell: failures are counted in a file).
q() {
    local region="$1"; shift
    local out
    if out=$(aws --region "$region" --output json "$@" 2>/dev/null); then
        printf '%s' "$out"
    else
        printf '%s %s\n' "$1" "$2" >> "$FAILED"
    fi
}

# report <title> <billed: yes|no|-> <lines>
report() {
    local title="$1" billed="$2" lines="$3"
    [[ -n "$lines" ]] || return 0
    LEFT=$((LEFT + 1))
    case "$billed" in
        yes) printf '\n✗ %s  [billed while it exists]\n' "$title" ;;
        *)   printf '\n✗ %s\n' "$title" ;;
    esac
    printf '%s\n' "$lines" | sed 's/^/    /'
}

ACCOUNT=$(aws sts get-caller-identity --query Account --output text 2>/dev/null)
echo "Account ${ACCOUNT}, region ${REGION} (+ us-east-1 for CloudFront and ACM)"

# ── The server ────────────────────────────────────────────────────────────
report "EC2 instances with the cipi-server role (the Cipi server: instance + EBS disk)" yes \
    "$(q "$REGION" ec2 describe-instances \
        --filters Name=instance-state-name,Values=pending,running,stopping,stopped \
        | jq -r '.Reservations[]?.Instances[]? | select((.IamInstanceProfile.Arn // "") | test("cipi")) |
                 "\(.InstanceId)  \(.InstanceType)  \(.State.Name)  \((.Tags // []) | map(select(.Key == "Name"))[0].Value // "")"')"

report "Elastic IPs not attached to anything" yes \
    "$(q "$REGION" ec2 describe-addresses \
        | jq -r '.Addresses[]? | select(.AssociationId == null) | "\(.PublicIp)  \(.AllocationId)"')"

report "EBS volumes not attached (left by a terminated instance)" yes \
    "$(q "$REGION" ec2 describe-volumes --filters Name=status,Values=available \
        | jq -r '.Volumes[]? | "\(.VolumeId)  \(.Size) GB  \(.VolumeType)  created \(.CreateTime)"')"

# ── sudo cipi serverless setup ───────────────────────────────────────────
report "NAT gateways made by Cipi (--nat=gateway)" yes \
    "$(q "$REGION" ec2 describe-nat-gateways \
        --filter Name=tag-key,Values=cipi:server Name=state,Values=pending,available \
        | jq -r '.NatGateways[]? | "\(.NatGatewayId)  \(.State)  subnet \(.SubnetId)"')"

report "Subnets made by Cipi (the functions' /26, the databases' two /27)" no \
    "$(q "$REGION" ec2 describe-subnets --filters Name=tag-key,Values=cipi:server \
        | jq -r '.Subnets[]? | "\(.SubnetId)  \(.CidrBlock)  \(.AvailabilityZone)"')"

report "Security groups made by Cipi" no \
    "$(q "$REGION" ec2 describe-security-groups \
        | jq -r '.SecurityGroups[]? | select(.GroupName | test("^cipi-")) | "\(.GroupId)  \(.GroupName)"')"

report "Network interfaces Lambda still holds (they go away up to ~20 min after the functions)" no \
    "$(q "$REGION" ec2 describe-network-interfaces --filters 'Name=description,Values=AWS Lambda VPC ENI*' \
        | jq -r '.NetworkInterfaces[]? | "\(.NetworkInterfaceId)  \(.Status)  \(.Description)"')"

# ── sudo cipi serverless enable ──────────────────────────────────────────
report "Lambda functions (cipi-<app>-web, cipi-<app>-artisan)" no \
    "$(q "$REGION" lambda list-functions \
        | jq -r '.Functions[]? | select(.FunctionName | startswith("cipi-")) | "\(.FunctionName)  \(.Runtime // "provided")  \(.MemorySize) MB"')"

report "CloudWatch log groups of the functions" yes \
    "$(q "$REGION" logs describe-log-groups --log-group-name-prefix /aws/lambda/cipi- \
        | jq -r '.logGroups[]? | "\(.logGroupName)  \((.storedBytes // 0) / 1048576 | floor) MB"')"

report "SSM parameters under /cipi/ (the apps' .env values)" no \
    "$(q "$REGION" ssm get-parameters-by-path --path /cipi/ --recursive \
        | jq -r '.Parameters[]?.Name' | sed -E 's#^(/cipi/[^/]+/).*#\1…#' | sort | uniq -c | awk '{print $2 "  (" $1 " parameters)"}')"

report "HTTP APIs in API Gateway (primary mode)" no \
    "$(q "$REGION" apigatewayv2 get-apis \
        | jq -r '.Items[]? | select(.Name | startswith("cipi-")) | "\(.ApiId)  \(.Name)  \(.ApiEndpoint)"')"

report "CloudFront distributions made by Cipi (primary mode)" yes \
    "$(q us-east-1 cloudfront list-distributions \
        | jq -r '.DistributionList.Items[]? | select((.Comment // "") | startswith("Cipi: ")) |
                 "\(.Id)  \(.DomainName)  enabled=\(.Enabled)  \(.Status)  \(.Comment)"')"

report "CloudFront functions (cipi-<app>-host)" no \
    "$(q us-east-1 cloudfront list-functions \
        | jq -r '.FunctionList.Items[]? | select(.Name | startswith("cipi-")) | .Name')"

report "ACM certificates in us-east-1 tagged by Cipi (primary mode)" no \
    "$(q us-east-1 resourcegroupstaggingapi get-resources --tag-filters Key=cipi:server \
        --resource-type-filters acm:certificate \
        | jq -r '.ResourceTagMappingList[]?.ResourceARN')"

# ── sudo cipi aws database|cache|queues ──────────────────────────────────
report "RDS instances (cipi-<server>-db, -pg, or an app's own)" yes \
    "$(q "$REGION" rds describe-db-instances \
        | jq -r '.DBInstances[]? | select(.DBInstanceIdentifier | startswith("cipi-")) |
                 "\(.DBInstanceIdentifier)  \(.Engine) \(.EngineVersion)  \(.DBInstanceClass)  \(.DBInstanceStatus)  deletion protection=\(.DeletionProtection)"')"

report "RDS snapshots (the final snapshot of a deleted instance is yours to delete)" yes \
    "$(q "$REGION" rds describe-db-snapshots --snapshot-type manual \
        | jq -r '.DBSnapshots[]? | select(.DBSnapshotIdentifier | startswith("cipi-")) |
                 "\(.DBSnapshotIdentifier)  \(.AllocatedStorage) GB  \(.SnapshotCreateTime)"')"

report "RDS automated backups kept after the instance was deleted" yes \
    "$(q "$REGION" rds describe-db-instance-automated-backups \
        | jq -r '.DBInstanceAutomatedBackups[]? | select((.DBInstanceIdentifier | startswith("cipi-")) and .Status == "retained") |
                 "\(.DBInstanceIdentifier)  \(.DbiResourceId)  retained"')"

report "RDS subnet groups made by Cipi" no \
    "$(q "$REGION" rds describe-db-subnet-groups \
        | jq -r '.DBSubnetGroups[]? | select(.DBSubnetGroupName | startswith("cipi-")) | .DBSubnetGroupName')"

report "ElastiCache instances (cipi-<server>-cache, or an app's own)" yes \
    "$(q "$REGION" elasticache describe-replication-groups \
        | jq -r '.ReplicationGroups[]? | select(.ReplicationGroupId | startswith("cipi-")) |
                 "\(.ReplicationGroupId)  \(.CacheNodeType // "")  \(.Status)"')"

report "ElastiCache snapshots" yes \
    "$(q "$REGION" elasticache describe-snapshots \
        | jq -r '.Snapshots[]? | select((.SnapshotName // "") | startswith("cipi-")) | .SnapshotName')"

report "ElastiCache users and user groups made by Cipi" no \
    "$( { q "$REGION" elasticache describe-users | jq -r '.Users[]? | select(.UserId | startswith("cipi")) | "user        \(.UserId)"'
          q "$REGION" elasticache describe-user-groups | jq -r '.UserGroups[]? | select(.UserGroupId | startswith("cipi")) | "user group  \(.UserGroupId)"'
        } | sed '/^$/d')"

report "ElastiCache subnet groups made by Cipi" no \
    "$(q "$REGION" elasticache describe-cache-subnet-groups \
        | jq -r '.CacheSubnetGroups[]? | select(.CacheSubnetGroupName | startswith("cipi-")) | .CacheSubnetGroupName')"

report "SQS queues of the apps (<queue>-cipi-<app> and their -dlq)" no \
    "$(q "$REGION" sqs list-queues \
        | jq -r '.QueueUrls[]? | split("/") | last | select(test("-cipi-"))')"

# ── sudo cipi aws mail|storage ───────────────────────────────────────────
report "S3 buckets named cipi-* (cipi-<app>-…: an app's files; cipi-lambda-…: packages and assets)" yes \
    "$(q "$REGION" s3api list-buckets \
        | jq -r '.Buckets[]? | select(.Name | startswith("cipi-")) | .Name')"

report "SES identities in ${REGION} (Cipi's and any other: check which are yours to keep)" no \
    "$(q "$REGION" sesv2 list-email-identities \
        | jq -r '.EmailIdentities[]? | "\(.IdentityName)  \(.IdentityType)  sending=\(.SendingEnabled)"')"

report "IAM users under /cipi/ (one per app, plus the proxy's invoke-only user)" no \
    "$(q "$REGION" iam list-users --path-prefix /cipi/ | jq -r '.Users[]? | .UserName')"

report "IAM roles under /cipi/ (cipi-<app>-lambda)" no \
    "$(q "$REGION" iam list-roles --path-prefix /cipi/ | jq -r '.Roles[]? | .RoleName')"

report "The server's IAM role and its policies — cipi-server, -lambda, -data, cipi-app-boundary (deleted by hand, last)" no \
    "$( { q "$REGION" iam list-roles | jq -r '.Roles[]? | select(.RoleName == "cipi-server") | "role    \(.RoleName)"'
          q "$REGION" iam list-policies --scope Local | jq -r '.Policies[]? | select(.PolicyName | startswith("cipi-")) | "policy  \(.PolicyName)"'
        } | sed '/^$/d')"

# ── Anything else carrying the tag ───────────────────────────────────────
report "Other resources tagged cipi:server in ${REGION}" no \
    "$(q "$REGION" resourcegroupstaggingapi get-resources --tag-filters Key=cipi:server \
        | jq -r '.ResourceTagMappingList[]?.ResourceARN' \
        | grep -Ev ':subnet/|:natgateway/|:elastic-ip/|:security-group/|:function:|:log-group:|/apis/|:s3:::|:rds:|:elasticache:|:sqs:' || true)"

echo
if [[ -s "$FAILED" ]]; then
    echo "Not checked — these calls were refused or failed (permissions?):"
    sort -u "$FAILED" | sed 's/^/    aws /'
fi
if (( LEFT == 0 )); then
    echo "✓ Nothing Cipi creates is left in ${REGION} (and us-east-1)."
    exit 0
fi
echo "${LEFT} kind(s) of resources are still there. See README.md → Turn it all off."
exit 1
